<?php

namespace Tests\Unit\Services;

use App\Contracts\TaxCalculationServiceInterface;
use App\Http\Controllers\Api\MasterDataApiController;
use App\Models\AnggaranRekening;
use App\Models\MasterChecklistItem;
use App\Models\MasterTarifPajak;
use App\Services\ReceiptService;
use App\Services\VerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaxCalculationTest extends TestCase
{
    use RefreshDatabase;

    private TaxCalculationServiceInterface $service;

    protected function setUp(): void
    {
        parent::setUp();

        // Resolusi instance service dari container atau instansiasi langsung
        $this->service = app(TaxCalculationServiceInterface::class);
    }

    /**
     * Test 1: Belanja ATK (B.1) <= Rp 2.000.000 bebas pemungutan PPN dan PPh 22
     * Sesuai PMK No. 59/PMK.03/2022 Pasal 18 ayat (1) huruf a:
     * Bendahara pemerintah dikecualikan dari pemungutan PPN dan PPh 22 untuk pembayaran <= Rp 2.000.000.
     */
    public function test_atk_di_bawah_atau_sama_dengan_2_juta_bebas_pungut_ppn_dan_pph22_pmk59(): void
    {
        $bruto = 1500000.0;
        $result = $this->service->calculateTax('B1_ATK', $bruto, ['has_npwp' => true]);

        $this->assertEquals($bruto, $result['nilai_bruto']);
        $this->assertEquals($bruto, $result['dpp'], 'DPP harus sama dengan Bruto jika bebas PPN (<= 2 juta)');
        $this->assertEquals(0.0, $result['ppn'], 'PPN harus 0 jika <= 2 juta (PMK 59/2022)');
        $this->assertEquals(0.0, $result['pph22'], 'PPh 22 harus 0 jika <= 2 juta (PMK 59/2022)');
        $this->assertEquals(0.0, $result['pbjt_mamin']);
        $this->assertEquals(0.0, $result['bea_meterai']);
        $this->assertEquals(0.0, $result['total_pajak']);
        $this->assertEquals($bruto, $result['nilai_neto'], 'Neto harus sama persis dengan Bruto');
    }

    /**
     * Test 2: Belanja ATK (B.1) tepat batas Rp 2.000.000 bebas pemungutan
     */
    public function test_atk_tepat_batas_2_juta_bebas_pungut_ppn_dan_pph22(): void
    {
        $bruto = 2000000.0;
        $result = $this->service->calculateTax('B1_ATK', $bruto, ['has_npwp' => true]);

        $this->assertEquals($bruto, $result['dpp']);
        $this->assertEquals(0.0, $result['ppn']);
        $this->assertEquals(0.0, $result['pph22']);
        $this->assertEquals(0.0, $result['total_pajak']);
        $this->assertEquals($bruto, $result['nilai_neto']);
    }

    /**
     * Test 3: Belanja ATK (B.1) > Rp 2.000.000 dengan NPWP (Bebas Drift Pembulatan Rp 1)
     * Kasus: Bruto Rp 2.220.000
     * DPP = round(2.220.000 / 1.11) = 2.000.000
     * PPN = 2.220.000 - 2.000.000 = 220.000
     * PPh 22 (1.5% dari DPP) = 1.5% * 2.000.000 = 30.000
     * Total Pajak = 220.000 + 30.000 = 250.000
     * Neto = 2.220.000 - 250.000 = 1.970.000
     */
    public function test_atk_di_atas_2_juta_hitung_dpp_ppn_dan_pph22_tanpa_drift_rp1(): void
    {
        $bruto = 2220000.0;
        $result = $this->service->calculateTax('B1_ATK', $bruto, ['has_npwp' => true]);

        $this->assertEquals(2000000.0, $result['dpp']);
        $this->assertEquals(220000.0, $result['ppn']);
        $this->assertEquals(30000.0, $result['pph22']);
        $this->assertEquals(0.0, $result['pbjt_mamin']);
        $this->assertEquals(0.0, $result['bea_meterai']);
        $this->assertEquals(250000.0, $result['total_pajak']);
        $this->assertEquals(1970000.0, $result['nilai_neto']);

        // Invarian pembulatan
        $this->assertEquals($bruto, $result['dpp'] + $result['ppn'], 'DPP + PPN wajib sama persis dengan Bruto');
    }

    /**
     * Test 4: Belanja ATK (B.1) tanpa NPWP dikenakan penalti PPh 22 sebesar 100% (tarif menjadi 3.0%)
     * Sesuai UU PPh / UU HPP: Wajib Pajak yang tidak memiliki NPWP dikenakan tarif 100% lebih tinggi (1.5% * 2 = 3.0%).
     * Bruto: Rp 2.220.000 -> DPP = Rp 2.000.000
     * PPN = Rp 220.000
     * PPh 22 (3.0% dari DPP) = 3.0% * 2.000.000 = 60.000
     * Total Pajak = 220.000 + 60.000 = 280.000
     * Neto = 2.220.000 - 280.000 = 1.940.000
     */
    public function test_atk_tanpa_npwp_dikenakan_penalti_pph22_100_persen(): void
    {
        $bruto = 2220000.0;
        $result = $this->service->calculateTax('B1_ATK', $bruto, ['has_npwp' => false]);

        $this->assertEquals(2000000.0, $result['dpp']);
        $this->assertEquals(220000.0, $result['ppn']);
        $this->assertEquals(60000.0, $result['pph22'], 'Tarif PPh 22 non-NPWP harus 3.0% (penalti 100%)');
        $this->assertEquals(280000.0, $result['total_pajak']);
        $this->assertEquals(1940000.0, $result['nilai_neto']);
    }

    /**
     * Test 5: Belanja Mamin (B.2) hanya dikenakan PBJT 10% dan MUTLAK bebas PPN pusat (UU HKPD No. 1/2022)
     * Berdasarkan UU HKPD No. 1/2022 dan Perda Kab. Garut No. 1/2024:
     * Objek PBJT Mamin (restoran/katering) dipungut Pemda 10% dan bukan objek PPN pusat.
     * Bruto: Rp 1.100.000
     * DPP = round(1.100.000 / 1.10) = 1.000.000
     * PBJT = 1.100.000 - 1.000.000 = 100.000
     * PPN = 0
     * Total Pajak = 100.000
     * Neto = 1.000.000
     */
    public function test_mamin_hanya_kena_pbjt_10_persen_dan_bebas_ppn(): void
    {
        $bruto = 1100000.0;
        $result = $this->service->calculateTax('B2_MAMIN', $bruto);

        $this->assertEquals(1000000.0, $result['dpp']);
        $this->assertEquals(0.0, $result['ppn'], 'Mamin mutlak bebas PPN pusat 11% (UU HKPD)');
        $this->assertEquals(100000.0, $result['pbjt_mamin'], 'PBJT Mamin Pemda Garut adalah 10%');
        $this->assertEquals(0.0, $result['pph22']);
        $this->assertEquals(100000.0, $result['total_pajak']);
        $this->assertEquals(1000000.0, $result['nilai_neto']);
    }

    /**
     * Test 6: Honorarium (B.3) PPh 21 berbasis Golongan PNS (PP 80/2010)
     * DPP = 100% Bruto (tidak dibagi 1.11, bebas PPN).
     * - Gol I & II: 0%
     * - Gol III: 5%
     * - Gol IV: 15%
     * - Non-ASN: 5%
     */
    public function test_honorarium_pph21_golongan_i_ii_iii_iv(): void
    {
        $bruto = 2000000.0;

        // Golongan I / II (0%)
        $resGol2 = $this->service->calculateTax('B3_HONOR', $bruto, ['golongan_asn' => 'GOLONGAN_II']);
        $this->assertEquals(0.0, $resGol2['pph21']);
        $this->assertEquals($bruto, $resGol2['nilai_neto']);

        // Golongan III (5%)
        $resGol3 = $this->service->calculateTax('B3_HONOR', $bruto, ['golongan_asn' => 'GOLONGAN_III']);
        $this->assertEquals(100000.0, $resGol3['pph21']); // 5% * 2.000.000
        $this->assertEquals(1900000.0, $resGol3['nilai_neto']);

        // Golongan IV (15%)
        $resGol4 = $this->service->calculateTax('B3_HONOR', $bruto, ['golongan_asn' => 'GOLONGAN_IV']);
        $this->assertEquals(300000.0, $resGol4['pph21']); // 15% * 2.000.000
        $this->assertEquals(1700000.0, $resGol4['nilai_neto']);

        // Non-ASN (2.5% efektif: 5% x 50% per PMK 168/2023)
        $resNonAsn = $this->service->calculateTax('B3_HONOR', $bruto, ['golongan_asn' => 'NON_ASN']);
        $this->assertEquals(50000.0, $resNonAsn['pph21']);
        $this->assertEquals(1950000.0, $resNonAsn['nilai_neto']);
    }

    /**
     * Test 7: Perjadin (B.4) default bebas pajak untuk SPPD biasa,
     * dan dikenakan PPh 23 (2.0% jika NPWP, 4.0% non-NPWP) jika is_sewa_kendaraan = true.
     */
    public function test_perjadin_sewa_kendaraan_kena_pph23(): void
    {
        $bruto = 1000000.0;

        // Default SPPD biasa -> bebas pajak
        $resDefault = $this->service->calculateTax('B4_PERJADIN', $bruto, ['has_npwp' => true]);
        $this->assertEquals(0.0, $resDefault['pph23']);
        $this->assertEquals(0.0, $resDefault['total_pajak']);
        $this->assertEquals($bruto, $resDefault['nilai_neto']);

        // Sewa Kendaraan dengan NPWP (2%)
        $resNpwp = $this->service->calculateTax('B4_PERJADIN', $bruto, [
            'has_npwp' => true,
            'is_sewa_kendaraan' => true,
        ]);
        $this->assertEquals(20000.0, $resNpwp['pph23']);
        $this->assertEquals(980000.0, $resNpwp['nilai_neto']);

        // Sewa Kendaraan tanpa NPWP (4% - surcharge 100%)
        $resNonNpwp = $this->service->calculateTax('B4_PERJADIN', $bruto, [
            'has_npwp' => false,
            'is_sewa_kendaraan' => true,
        ]);
        $this->assertEquals(40000.0, $resNonNpwp['pph23']);
        $this->assertEquals(960000.0, $resNonNpwp['nilai_neto']);
    }

    /**
     * Test 8: Bea Meterai Rp 10.000 hanya wajib pada transaksi > Rp 5.000.000 (UU No. 10/2020)
     * Dan Bea Meterai TIDAK mengurangi nilai neto pembayaran ke rekanan.
     */
    public function test_bea_meterai_hanya_aktif_di_atas_5_juta_dan_tidak_potong_neto(): void
    {
        // Transaksi tepat 5 juta -> bebas meterai
        $res5Juta = $this->service->calculateTax('B1_ATK', 5000000.0, ['has_npwp' => true]);
        $this->assertEquals(0.0, $res5Juta['bea_meterai']);

        // Transaksi 6 juta -> wajib meterai Rp 10.000
        $res6Juta = $this->service->calculateTax('B1_ATK', 6000000.0, ['has_npwp' => true]);
        $this->assertEquals(10000.0, $res6Juta['bea_meterai']);

        // Memastikan bea meterai tidak memotong neto pembayaran
        $dpp = round(6000000.0 / 1.11);
        $ppn = 6000000.0 - $dpp;
        $pph22 = round(0.015 * $dpp);
        $expectedTotalPajak = $ppn + $pph22;
        $expectedNeto = 6000000.0 - $expectedTotalPajak;

        $this->assertEquals($expectedTotalPajak, $res6Juta['total_pajak']);
        $this->assertEquals($expectedNeto, $res6Juta['nilai_neto'], 'Neto tidak boleh dipotong bea meterai');

        // Memverifikasi Bea Meterai tercatat pada rincian_pajak sebagai dokumen fiskal
        $meteraiItems = array_values(array_filter(
            $res6Juta['rincian_pajak'],
            fn ($p) => $p['kode_pajak'] === 'BEA_METERAI'
        ));
        $this->assertCount(1, $meteraiItems, 'Bea Meterai wajib tercatat pada rincian_pajak untuk transaksi > 5 juta');
        $this->assertEquals('Bea Meterai Lunas', $meteraiItems[0]['nama_pajak']);
        $this->assertEquals(0.0, $meteraiItems[0]['tarif']);
        $this->assertEquals('FIXED', $meteraiItems[0]['tipe_tarif']);
        $this->assertEquals(10000.0, $meteraiItems[0]['nominal']);
        $this->assertEquals(0.0, $meteraiItems[0]['dpp']);
    }

    /**
     * Test 9: Normalisasi kode kategori rekening belanja format RAK (B.1 s.d. B.6)
     */
    public function test_kategori_rak_format_titik_dinormalisasi_dengan_benar(): void
    {
        // B.1 -> ATK
        $resB1 = $this->service->calculateTax('B.1', 2220000.0, ['has_npwp' => true]);
        $this->assertEquals(220000.0, $resB1['ppn']);
        $this->assertEquals(30000.0, $resB1['pph22']);

        // B.2 -> Mamin
        $resB2 = $this->service->calculateTax('B.2', 1100000.0);
        $this->assertEquals(100000.0, $resB2['pbjt_mamin']);
        $this->assertEquals(0.0, $resB2['ppn']);

        // B.3 -> Honorarium
        $resB3 = $this->service->calculateTax('B.3', 2000000.0, ['golongan_asn' => 'GOLONGAN_III']);
        $this->assertEquals(100000.0, $resB3['pph21']);

        // B.4 -> Perjadin (default bebas pajak, sewa kendaraan kena PPh 23)
        $resB4Default = $this->service->calculateTax('B.4', 1000000.0, ['has_npwp' => true]);
        $this->assertEquals(0.0, $resB4Default['pph23']);

        $resB4Sewa = $this->service->calculateTax('B.4', 1000000.0, [
            'has_npwp' => true,
            'is_sewa_kendaraan' => true,
        ]);
        $this->assertEquals(20000.0, $resB4Sewa['pph23']);

        // B.5 -> Jasa Pemeliharaan (<= 2jt bebas PPN, kena PPh 23 2%)
        $resB5 = $this->service->calculateTax('B.5', 500000.0, ['has_npwp' => true]);
        $this->assertEquals(0.0, $resB5['ppn']);
        $this->assertEquals(10000.0, $resB5['pph23']);
        $this->assertEquals(490000.0, $resB5['nilai_neto']);

        // B.6 -> Belanja Modal (<= 2jt bebas PPN dan PPh 22 per PMK 59/2022)
        $resB6 = $this->service->calculateTax('B.6', 500000.0, ['has_npwp' => true]);
        $this->assertEquals(0.0, $resB6['total_pajak']);
        $this->assertEquals(500000.0, $resB6['nilai_neto']);
    }

    /**
     * Test 10: Belanja Pemeliharaan (B.5) menghitung PPh 23 dan PPN > Rp 2 juta sesuai PMK 59/2022.
     */
    public function test_pemeliharaan_b5_menghitung_pph23_dan_ppn_sesuai_ambang_2_juta(): void
    {
        // <= 2 juta: bebas PPN, kena PPh 23 (2% NPWP / 4% Non-NPWP)
        $resSmall = $this->service->calculateTax('B5_PEMELIHARAAN', 1000000.0, ['has_npwp' => true]);
        $this->assertEquals(0.0, $resSmall['ppn']);
        $this->assertEquals(20000.0, $resSmall['pph23']);
        $this->assertEquals(980000.0, $resSmall['nilai_neto']);
        $this->assertTrue($this->service->validateTaxCompliance(1000000.0, $resSmall));

        // > 2 juta (PKP + NPWP): DPP = 2jt, PPN = 220rb, PPh 23 = 40rb
        $resLargeNpwp = $this->service->calculateTax('B5_PEMELIHARAAN', 2220000.0, ['has_npwp' => true]);
        $this->assertEquals(2000000.0, $resLargeNpwp['dpp']);
        $this->assertEquals(220000.0, $resLargeNpwp['ppn']);
        $this->assertEquals(40000.0, $resLargeNpwp['pph23']);
        $this->assertEquals(260000.0, $resLargeNpwp['total_pajak']);
        $this->assertEquals(1960000.0, $resLargeNpwp['nilai_neto']);
        $this->assertTrue($this->service->validateTaxCompliance(2220000.0, $resLargeNpwp));

        // > 2 juta (PKP + Non-NPWP): PPh 23 = 80rb (4%)
        $resLargeNonNpwp = $this->service->calculateTax('B5_PEMELIHARAAN', 2220000.0, ['has_npwp' => false]);
        $this->assertEquals(80000.0, $resLargeNonNpwp['pph23']);
        $this->assertEquals(1920000.0, $resLargeNonNpwp['nilai_neto']);
        $this->assertTrue($this->service->validateTaxCompliance(2220000.0, $resLargeNonNpwp));
    }

    /**
     * Test 11: Belanja Modal (B.6) mengikuti aturan PPN & PPh 22 PMK 59/2022 seperti B.1.
     */
    public function test_belanja_modal_b6_menghitung_ppn_dan_pph22_di_atas_2_juta(): void
    {
        $resSmall = $this->service->calculateTax('B6_MODAL', 2000000.0, ['has_npwp' => true]);
        $this->assertEquals(0.0, $resSmall['ppn']);
        $this->assertEquals(0.0, $resSmall['pph22']);
        $this->assertTrue($this->service->validateTaxCompliance(2000000.0, $resSmall));

        $resLarge = $this->service->calculateTax('B6_MODAL', 2220000.0, ['has_npwp' => true]);
        $this->assertEquals(2000000.0, $resLarge['dpp']);
        $this->assertEquals(220000.0, $resLarge['ppn']);
        $this->assertEquals(30000.0, $resLarge['pph22']);
        $this->assertEquals(1970000.0, $resLarge['nilai_neto']);
        $this->assertTrue($this->service->validateTaxCompliance(2220000.0, $resLarge));
    }

    /**
     * Test 10: Validasi Kepatuhan Pajak (validateTaxCompliance)
     * - Keseimbangan matematis Neto = Bruto - Total Pajak
     * - Tidak boleh ada PPN dan PBJT secara bersamaan
     */
    public function test_validasi_kepatuhan_pajak_berhasil(): void
    {
        $res = $this->service->calculateTax('B1_ATK', 2220000.0, ['has_npwp' => true]);
        $isValid = $this->service->validateTaxCompliance(2220000.0, $res);

        $this->assertTrue($isValid);
    }

    /**
     * Test 10: Invarian matematis fundamental pada beragam nominal acak
     */
    public function test_invarian_keseimbangan_matematis_bruto_kurang_total_pajak_sama_dengan_neto(): void
    {
        $testCases = [
            ['B1_ATK', 750000.0, ['has_npwp' => true]],
            ['B1_ATK', 3450000.0, ['has_npwp' => false]],
            ['B2_MAMIN', 1850000.0, []],
            ['B3_HONOR', 4500000.0, ['golongan_asn' => 'GOLONGAN_IV']],
            ['B3_HONOR', 2000000.0, ['golongan_asn' => 'NON_ASN']],
            ['B4_PERJADIN', 2500000.0, ['has_npwp' => false, 'is_sewa_kendaraan' => true]],
            ['B5_PEMELIHARAAN', 3330000.0, ['has_npwp' => true]],
            ['B6_MODAL', 6660000.0, ['has_npwp' => false]],
        ];

        foreach ($testCases as [$kategori, $bruto, $opts]) {
            $result = $this->service->calculateTax($kategori, $bruto, $opts);

            $this->assertEquals(
                $bruto,
                round($result['nilai_neto'] + $result['total_pajak'], 2),
                "Pelanggaran invarian: Bruto != Neto + Total Pajak pada kategori $kategori, bruto $bruto"
            );
        }
    }

    public function test_fractional_bruto_rounds_cleanly_and_zero_bruto_produces_no_zero_tax_rows(): void
    {
        $resFrac = $this->service->calculateTax('B1_ATK', 2500000.33, ['has_npwp' => true]);
        $this->assertSame(2500000.33, round($resFrac['nilai_neto'] + $resFrac['total_pajak'], 2));
        $this->assertSame(round($resFrac['ppn'], 2), $resFrac['ppn']);

        $resZero = $this->service->calculateTax('B2', 0.0);
        $this->assertSame([], $resZero['rincian_pajak']);
    }

    public function test_atk_dan_modal_non_pkp_bebas_ppn_dan_pph22_dari_bruto(): void
    {
        $bruto = 3000000.0;
        $result = $this->service->calculateTax('B1_ATK', $bruto, [
            'has_npwp' => true,
            'is_pkp' => false,
        ]);

        $this->assertEquals($bruto, $result['dpp']);
        $this->assertEquals(0.0, $result['ppn'], 'Vendor Non-PKP tidak boleh dipungut PPN');
        $this->assertEquals(45000.0, $result['pph22'], 'PPh 22 1.5% dihitung dari bruto saat Non-PKP');
        $this->assertEquals(45000.0, $result['total_pajak']);
        $this->assertEquals(2955000.0, $result['nilai_neto']);
    }

    public function test_pph22_menggunakan_ambang_batas_dinamis_sendiri(): void
    {
        MasterTarifPajak::updateOrCreate(
            ['tahun_anggaran' => (int) date('Y'), 'kode_pajak' => 'PPH22_NPWP'],
            [
                'nama_pajak' => 'PPh Pasal 22 (1.5%)',
                'tarif' => 0.015,
                'ambang_batas' => 1000000.0,
                'nominal_tetap' => 0.0,
                'is_active' => true,
            ]
        );

        $result = $this->service->calculateTax('B6_MODAL', 1500000.0, [
            'has_npwp' => true,
            'is_pkp' => true,
        ]);

        $this->assertEquals(0.0, $result['ppn'], 'PPN masih <= ambang batas 2 juta');
        $this->assertEquals(22500.0, $result['pph22'], 'PPh 22 harus aktif sesuai ambang batas dinamis Rp 1 juta');
        $this->assertEquals(1477500.0, $result['nilai_neto']);
    }

    public function test_out_of_range_pph21_custom_rate_throws_invalid_argument_exception(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->service->calculateTax('B3_HONOR', 1000000.0, [
            'golongan_asn' => 'NON_ASN',
            'pph21_custom_rate' => 1.5,
        ]);
    }

    public function test_normalize_kategori_edge_cases_and_empty_category_tax(): void
    {
        // Prefix tidak disengaja (B10) tidak boleh dinormalisasi menjadi B.1
        $this->assertSame('B10', AnggaranRekening::normalizeKategoriBelanja('B10', defaultToB1: false));
        $this->assertSame('B10', AnggaranRekening::normalizeKategoriBelanja('B10', longFormat: true, defaultToB1: false));

        // Alias historis tetap dipetakan dengan benar
        $this->assertSame('B.5', AnggaranRekening::normalizeKategoriBelanja('B5_MODAL', defaultToB1: false));
        $this->assertSame('B.6', AnggaranRekening::normalizeKategoriBelanja('B6_LAINNYA', defaultToB1: false));

        // Kategori kosong tetap kosong bila defaultToB1: false
        $this->assertSame('', AnggaranRekening::normalizeKategoriBelanja('', defaultToB1: false));

        // Kategori kosong di TaxCalculationService tetap 0% pajak (bukan B1_ATK)
        $res = $this->service->calculateTax('', 3000000.0, ['has_npwp' => true]);
        $this->assertEquals(0.0, $res['total_pajak']);
        $this->assertEquals(3000000.0, $res['nilai_neto']);

        // MasterDataApiController::checklist('') tidak mengembalikan checklist B.1
        MasterChecklistItem::create([
            'kategori_belanja' => 'B.1',
            'kode_item' => 'DOC_B1_TEST',
            'nama_item' => 'Test Item B.1',
            'is_required' => true,
            'is_active' => true,
            'urutan' => 1,
        ]);
        $checklistResponse = app(MasterDataApiController::class)->checklist('');
        $this->assertSame([], $checklistResponse->getData(true)['data']);

        // VerificationService::normalizeChecklistCategory('') tetap kosong (bukan B.1)
        $verifService = app(VerificationService::class);
        $verifMethod = new \ReflectionMethod($verifService, 'normalizeChecklistCategory');
        $this->assertSame('', $verifMethod->invoke($verifService, ''));

        // ReceiptService::resolveCukupKuitansiFlag() tetap menolak kategori kosong
        $receiptService = app(ReceiptService::class);
        $flagMethod = new \ReflectionMethod($receiptService, 'resolveCukupKuitansiFlag');
        $emptyRekening = new AnggaranRekening(['kategori_belanja' => '']);
        $this->expectException(\InvalidArgumentException::class);
        $flagMethod->invoke($receiptService, $emptyRekening, ['is_cukup_kuitansi' => true]);
    }
}
