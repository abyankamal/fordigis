<?php

namespace Tests\Feature;

use App\Models\AnggaranKasBulanan;
use App\Models\AnggaranRekening;
use App\Models\Kuitansi;
use App\Models\Pegawai;
use App\Models\PptkSubkegiatanAssignment;
use App\Models\UnitKerja;
use App\Models\User;
use App\Services\ReceiptService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SppdKelurahanKecamatanRekeningTest extends TestCase
{
    use RefreshDatabase;

    private function seedUnitsAndRekening(): array
    {
        $kecamatan = UnitKerja::create([
            'kode_unit' => '7.01.0.00.0.00.41.0000',
            'nama_unit' => 'Kecamatan Tarogong Kidul',
            'tipe' => 'KECAMATAN',
            'pejabat_nama' => 'AHMAD MAWARDI,AP,.SE',
            'pejabat_nip' => '197005101990091001',
            'pejabat_jabatan' => 'Camat Tarogong Kidul',
            'bendahara_nama' => 'YADI MULYADI',
            'bendahara_nip' => '197402062010011006',
            'is_active' => true,
        ]);

        $kelurahanA = UnitKerja::create([
            'kode_unit' => '7.01.0.00.0.00.41.0006',
            'nama_unit' => 'Kelurahan Jayawaras',
            'tipe' => 'KELURAHAN',
            'pejabat_nama' => 'YOYO,S.IP',
            'pejabat_nip' => '197503132010011007',
            'pejabat_jabatan' => 'Lurah Jayawaras',
            'is_active' => true,
        ]);

        $kelurahanB = UnitKerja::create([
            'kode_unit' => '7.01.0.00.0.00.41.0001',
            'nama_unit' => 'Kelurahan Pataruman',
            'tipe' => 'KELURAHAN',
            'is_active' => true,
        ]);

        $rekSppdKec = AnggaranRekening::create([
            'unit_kerja_id' => $kecamatan->id,
            'tahun_anggaran' => 2026,
            'kode_sub_kegiatan' => '7.01.01.2.01.01',
            'nama_sub_kegiatan' => 'Koordinasi Pemerintahan Kecamatan',
            'kode_rekening' => '5.1.02.04.01.0003',
            'nama_rekening' => 'Belanja Perjalanan Dinas Dalam Kota',
            'kategori_belanja' => 'B.4',
            'pagu_dpa' => 10000000,
        ]);

        $rekAtkKec = AnggaranRekening::create([
            'unit_kerja_id' => $kecamatan->id,
            'tahun_anggaran' => 2026,
            'kode_sub_kegiatan' => '7.01.01.2.01.02',
            'nama_sub_kegiatan' => 'Administrasi Umum Kecamatan',
            'kode_rekening' => '5.1.02.01.01.0024',
            'nama_rekening' => 'Belanja ATK',
            'kategori_belanja' => 'B.1',
            'pagu_dpa' => 5000000,
        ]);

        $rekHibahKelB = AnggaranRekening::create([
            'unit_kerja_id' => $kelurahanB->id,
            'tahun_anggaran' => 2026,
            'kode_sub_kegiatan' => '7.01.02.2.01.01',
            'nama_sub_kegiatan' => 'Hibah Kelurahan Pataruman',
            'kode_rekening' => '5.1.05.05.01.0001',
            'nama_rekening' => 'Belanja Hibah',
            'kategori_belanja' => 'B.1',
            'pagu_dpa' => 5000000,
        ]);

        return [$kecamatan, $kelurahanA, $kelurahanB, $rekSppdKec, $rekAtkKec, $rekHibahKelB];
    }

    public function test_kelurahan_bpp_can_input_kecamatan_sppd_rekening_only_and_pptk_can_access_receipt(): void
    {
        [, $kelurahanA, , $rekSppdKec, $rekAtkKec, $rekHibahKelB] = $this->seedUnitsAndRekening();

        $bppKelA = User::factory()->create(['role' => 'BPP', 'unit_kerja_id' => $kelurahanA->id]);
        $pptkKelA = User::factory()->create(['role' => 'PPTK_KEL', 'unit_kerja_id' => $kelurahanA->id]);

        PptkSubkegiatanAssignment::create([
            'user_id' => $pptkKelA->id,
            'unit_kerja_id' => $kelurahanA->id,
            'kode_sub_kegiatan' => '7.01.02.2.01.99',
        ]);

        $this->assertTrue($bppKelA->canInputRekening($rekSppdKec));
        $this->assertFalse($bppKelA->canInputRekening($rekAtkKec));
        $this->assertFalse($bppKelA->canInputRekening($rekHibahKelB));

        $kuitansi = Kuitansi::create([
            'nomor_kuitansi' => 'KW-KEL-SPPD-01',
            'unit_kerja_id' => $kelurahanA->id,
            'anggaran_rekening_id' => $rekSppdKec->id,
            'user_id' => $bppKelA->id,
            'bulan_anggaran' => 10,
            'tanggal_transaksi' => '2026-10-19',
            'uraian' => 'Perjadin Kelurahan',
            'nama_penerima' => 'Lina Maryati',
            'nominal_bruto' => 70000,
            'total_pajak' => 0,
            'nominal_neto' => 70000,
            'status' => 'MENUNGGU_PPTK',
        ]);

        $this->assertTrue($pptkKelA->canAccessReceipt($kuitansi));
    }

    public function test_kelurahan_receipt_preserves_unit_kerja_id_on_create_and_update_and_blocks_non_sppd_switch(): void
    {
        [, $kelurahanA, , $rekSppdKec] = $this->seedUnitsAndRekening();
        $bppKelA = User::factory()->create(['role' => 'BPP', 'unit_kerja_id' => $kelurahanA->id]);

        $rekHibahKelA = AnggaranRekening::create([
            'unit_kerja_id' => $kelurahanA->id,
            'tahun_anggaran' => 2026,
            'kode_sub_kegiatan' => '7.01.02.2.01.01',
            'nama_sub_kegiatan' => 'Hibah Kelurahan Jayawaras',
            'kode_rekening' => '5.1.05.05.01.0001',
            'nama_rekening' => 'Belanja Hibah',
            'kategori_belanja' => 'B.1',
            'pagu_dpa' => 5000000,
        ]);

        // 1. Store via API dengan rekening SPPD Kecamatan tetap mencatat unit_kerja_id Kelurahan A
        $storeRes = $this->actingAs($bppKelA)
            ->postJson('/api/v1/receipts', [
                'anggaran_rekening_id' => $rekSppdKec->id,
                'bulan_anggaran' => 10,
                'tanggal_transaksi' => '2026-10-19',
                'uraian' => 'Perjadin Kelurahan Jayawaras',
                'nama_penerima' => 'Lina Maryati',
                'golongan_asn' => 'GOLONGAN_III',
                'items' => [
                    ['nama_barang' => 'Uang Transpor Lokal', 'volume' => 1, 'satuan' => 'Kegiatan', 'harga_satuan' => 70000],
                ],
            ])
            ->assertCreated();

        $kuitansiId = $storeRes->json('data.id');
        $this->assertDatabaseHas('kuitansi', [
            'id' => $kuitansiId,
            'unit_kerja_id' => $kelurahanA->id,
            'anggaran_rekening_id' => $rekSppdKec->id,
        ]);

        // 2. Update via API tidak menggeser unit_kerja_id ke Kecamatan
        $this->actingAs($bppKelA)
            ->putJson("/api/v1/receipts/{$kuitansiId}", [
                'anggaran_rekening_id' => $rekSppdKec->id,
                'bulan_anggaran' => 10,
                'tanggal_transaksi' => '2026-10-19',
                'uraian' => 'Perjadin Kelurahan Jayawaras (Revisi)',
                'nama_penerima' => 'Lina Maryati',
                'golongan_asn' => 'GOLONGAN_III',
                'items' => [
                    ['nama_barang' => 'Uang Transpor Lokal', 'volume' => 1, 'satuan' => 'Kegiatan', 'harga_satuan' => 70000],
                ],
            ])
            ->assertOk();

        $this->assertDatabaseHas('kuitansi', [
            'id' => $kuitansiId,
            'unit_kerja_id' => $kelurahanA->id,
        ]);

        // 3. Kuitansi non-SPPD (B.1) ditolak 422 jika dipindah ke rekening SPPD Kecamatan
        $nonSppd = Kuitansi::create([
            'nomor_kuitansi' => 'KW-HIBAH-01',
            'unit_kerja_id' => $kelurahanA->id,
            'anggaran_rekening_id' => $rekHibahKelA->id,
            'user_id' => $bppKelA->id,
            'bulan_anggaran' => 10,
            'tanggal_transaksi' => '2026-10-19',
            'uraian' => 'Hibah',
            'nama_penerima' => 'Penerima',
            'nominal_bruto' => 100000,
            'total_pajak' => 0,
            'nominal_neto' => 100000,
            'status' => 'DRAFT',
        ]);

        $this->actingAs($bppKelA)
            ->putJson("/api/v1/receipts/{$nonSppd->id}", [
                'anggaran_rekening_id' => $rekSppdKec->id,
                'bulan_anggaran' => 10,
                'tanggal_transaksi' => '2026-10-19',
                'uraian' => 'Coba pindah ke SPPD Kecamatan',
                'nama_penerima' => 'Penerima',
                'items' => [
                    ['nama_barang' => 'Item', 'volume' => 1, 'satuan' => 'Paket', 'harga_satuan' => 100000],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_REKENING_CROSS_UNIT');
    }

    public function test_kelurahan_sppd_assignment_validates_rekening_and_converts_to_kelurahan_kuitansi(): void
    {
        [, $kelurahanA, , $rekSppdKec, $rekAtkKec, $rekHibahKelB] = $this->seedUnitsAndRekening();

        $bppKelA = User::factory()->create(['role' => 'BPP', 'unit_kerja_id' => $kelurahanA->id]);
        $pptkKelA = User::factory()->create(['role' => 'PPTK_KEL', 'unit_kerja_id' => $kelurahanA->id]);

        $pegawai = Pegawai::create([
            'unit_kerja_id' => $kelurahanA->id,
            'status_kepegawaian' => 'ASN',
            'nip' => '196612111986032003',
            'nama' => 'Lina Maryati',
            'jabatan' => 'Kasi Pemerintahan',
            'golongan' => 'Penata III/c',
            'is_active' => true,
        ]);

        // Rekening non-SPPD Kecamatan ditolak 403
        $this->actingAs($bppKelA)
            ->postJson('/api/v1/sppd-assignments', [
                'anggaran_rekening_id' => $rekAtkKec->id,
                'maksud_perjalanan' => 'Rapat PBB',
                'tempat_berangkat' => 'Jayawaras',
                'tempat_tujuan' => 'Kecamatan',
                'tanggal_berangkat' => '2026-10-21',
                'tanggal_kembali' => '2026-10-21',
                'peserta' => [['pegawai_id' => $pegawai->id]],
            ])
            ->assertForbidden();

        // Rekening Kelurahan lain ditolak 403
        $this->actingAs($bppKelA)
            ->postJson('/api/v1/sppd-assignments', [
                'anggaran_rekening_id' => $rekHibahKelB->id,
                'maksud_perjalanan' => 'Rapat PBB',
                'tempat_berangkat' => 'Jayawaras',
                'tempat_tujuan' => 'Kecamatan',
                'tanggal_berangkat' => '2026-10-21',
                'tanggal_kembali' => '2026-10-21',
                'peserta' => [['pegawai_id' => $pegawai->id]],
            ])
            ->assertForbidden();

        // Rekening SPPD Kecamatan diterima 201
        $createRes = $this->actingAs($bppKelA)
            ->postJson('/api/v1/sppd-assignments', [
                'anggaran_rekening_id' => $rekSppdKec->id,
                'maksud_perjalanan' => 'Rapat PBB',
                'tempat_berangkat' => 'Jayawaras',
                'tempat_tujuan' => 'Kecamatan',
                'tanggal_berangkat' => '2026-10-21',
                'tanggal_kembali' => '2026-10-21',
                'peserta' => [
                    [
                        'pegawai_id' => $pegawai->id,
                        'nomor_spd' => '001/SPD/KEL/X/2026',
                        'biaya_items' => [
                            ['uraian_biaya' => 'Uang Transpor Lokal', 'nominal' => 70000],
                        ],
                    ],
                ],
            ])
            ->assertCreated();

        $assignmentId = $createRes->json('data.id');

        // PPTK Kelurahan ditolak 403 saat mencoba mengonversi penugasan SPPD menjadi Kuitansi
        $this->actingAs($pptkKelA)
            ->postJson("/api/v1/sppd-assignments/{$assignmentId}/convert-kuitansi", [
                'anggaran_rekening_id' => $rekSppdKec->id,
                'bulan_anggaran' => 10,
            ])
            ->assertForbidden();

        // BPP Kelurahan dapat mengonversi penugasan SPPD Kelurahannya menjadi Kuitansi SPPD Kecamatan (200)
        $this->actingAs($bppKelA)
            ->postJson("/api/v1/sppd-assignments/{$assignmentId}/convert-kuitansi", [
                'anggaran_rekening_id' => $rekSppdKec->id,
                'bulan_anggaran' => 10,
            ])
            ->assertOk()
            ->assertJsonPath('data.kuitansi.unit_kerja_id', $kelurahanA->id)
            ->assertJsonPath('data.kuitansi.anggaran_rekening_id', $rekSppdKec->id);
    }

    public function test_budget_sub_activities_and_rak_context_support_kecamatan_sppd_for_kelurahan(): void
    {
        [$kecamatan, $kelurahanA, , $rekSppdKec, $rekAtkKec] = $this->seedUnitsAndRekening();

        $bppKelA = User::factory()->create(['role' => 'BPP', 'unit_kerja_id' => $kelurahanA->id]);
        $bpKec = User::factory()->create(['role' => 'BP', 'unit_kerja_id' => $kecamatan->id]);

        // BPP Kelurahan dengan include_kecamatan_sppd=1 melihat B.4 Kecamatan, tidak melihat B.1 Kecamatan
        $subRes = $this->actingAs($bppKelA)
            ->getJson('/api/v1/budget/sub-activities?include_kecamatan_sppd=1')
            ->assertOk();

        $allCodes = collect($subRes->json('data'))
            ->flatMap(fn ($sub) => collect($sub['rekening'] ?? [])->pluck('code'))
            ->all();

        $this->assertContains('5.1.02.04.01.0003', $allCodes);
        $this->assertNotContains('5.1.02.01.01.0024', $allCodes);

        // BP Kecamatan membuka penugasan Kelurahan A dengan unit_id + include_kecamatan_sppd=1 tetap mendapat B.4 Kecamatan
        $skpdRes = $this->actingAs($bpKec)
            ->getJson("/api/v1/budget/sub-activities?unit_id={$kelurahanA->id}&include_kecamatan_sppd=1")
            ->assertOk();

        $skpdCodes = collect($skpdRes->json('data'))
            ->flatMap(fn ($sub) => collect($sub['rekening'] ?? [])->pluck('code'))
            ->all();

        $this->assertContains('5.1.02.04.01.0003', $skpdCodes);

        // rakContext: BPP Kelurahan boleh akses B.4 Kecamatan, ditolak 403 untuk B.1 Kecamatan
        AnggaranKasBulanan::create([
            'anggaran_rekening_id' => $rekSppdKec->id,
            'bulan' => 10,
            'alokasi_pagu' => 2000000,
            'terkunci_bulan' => 0,
            'realisasi_bulan' => 0,
        ]);

        $this->actingAs($bppKelA)
            ->getJson("/api/v1/budget/rak-context/{$rekSppdKec->id}?month=10")
            ->assertOk();

        $this->actingAs($bppKelA)
            ->getJson("/api/v1/budget/rak-context/{$rekAtkKec->id}?month=10")
            ->assertForbidden();

        // PPTK Kelurahan ber-assignment tetap menerima B.4 Kecamatan pada include_kecamatan_sppd=1 & rakContext, namun 403 untuk B.1 Kecamatan
        $pptkKelA = User::factory()->create(['role' => 'PPTK_KEL', 'unit_kerja_id' => $kelurahanA->id]);
        PptkSubkegiatanAssignment::create([
            'unit_kerja_id' => $kelurahanA->id,
            'user_id' => $pptkKelA->id,
            'kode_sub_kegiatan' => '7.01.03.2.02.0001',
            'tahun_anggaran' => (int) date('Y'),
        ]);

        $pptkSubRes = $this->actingAs($pptkKelA)
            ->getJson('/api/v1/budget/sub-activities?include_kecamatan_sppd=1')
            ->assertOk();

        $pptkCodes = collect($pptkSubRes->json('data'))
            ->flatMap(fn ($sub) => collect($sub['rekening'] ?? [])->pluck('code'))
            ->all();

        $this->assertContains('5.1.02.04.01.0003', $pptkCodes);
        $this->assertNotContains('5.1.02.01.01.0024', $pptkCodes);

        $this->actingAs($pptkKelA)
            ->getJson("/api/v1/budget/rak-context/{$rekSppdKec->id}?month=10")
            ->assertOk();

        $this->actingAs($pptkKelA)
            ->getJson("/api/v1/budget/rak-context/{$rekAtkKec->id}?month=10")
            ->assertForbidden();
    }

    public function test_end_to_end_kelurahan_sppd_using_kecamatan_rekening_flows_through_lurah_and_reserves_kecamatan_pagu(): void
    {
        Storage::fake('local');

        [, $kelurahanA, , $rekSppdKec] = $this->seedUnitsAndRekening();

        AnggaranKasBulanan::create([
            'anggaran_rekening_id' => $rekSppdKec->id,
            'bulan' => 10,
            'alokasi_pagu' => 2000000,
            'terkunci_bulan' => 0,
            'realisasi_bulan' => 0,
        ]);

        $bppKelA = User::factory()->create(['role' => 'BPP', 'unit_kerja_id' => $kelurahanA->id]);
        $pptkKelA = User::factory()->create(['role' => 'PPTK_KEL', 'unit_kerja_id' => $kelurahanA->id]);
        $lurahKelA = User::factory()->create(['role' => 'LURAH', 'unit_kerja_id' => $kelurahanA->id]);

        $pegawai = Pegawai::create([
            'unit_kerja_id' => $kelurahanA->id,
            'status_kepegawaian' => 'NON_ASN',
            'nip' => null,
            'nama' => 'Teguh Rahayu',
            'jabatan' => 'Pelaksana',
            'is_active' => true,
        ]);

        // 1. Buat penugasan SPPD Kelurahan memakai rekening Kecamatan
        $createRes = $this->actingAs($bppKelA)
            ->postJson('/api/v1/sppd-assignments', [
                'anggaran_rekening_id' => $rekSppdKec->id,
                'maksud_perjalanan' => 'Koordinasi Kecamatan',
                'tempat_berangkat' => 'Jayawaras',
                'tempat_tujuan' => 'Kecamatan Tarogong Kidul',
                'tanggal_berangkat' => '2026-10-19',
                'tanggal_kembali' => '2026-10-19',
                'peserta' => [
                    [
                        'pegawai_id' => $pegawai->id,
                        'nomor_spd' => '001/SPD/JW/X/2026',
                        'biaya_items' => [
                            ['uraian_biaya' => 'Uang Transpor Lokal', 'nominal' => 70000],
                        ],
                    ],
                ],
            ])
            ->assertCreated();

        $assignmentId = $createRes->json('data.id');

        // 2. Konversi ke Kuitansi SPJ
        $convertRes = $this->actingAs($bppKelA)
            ->postJson("/api/v1/sppd-assignments/{$assignmentId}/convert-kuitansi", [
                'anggaran_rekening_id' => $rekSppdKec->id,
                'bulan_anggaran' => 10,
            ])
            ->assertOk();

        $kuitansiId = $convertRes->json('data.kuitansi_id');

        // 3. Unggah lampiran & foto keberangkatan -> unit_kerja_id tetap Kelurahan A
        $this->actingAs($bppKelA)
            ->post("/api/v1/receipts/{$kuitansiId}", [
                '_method' => 'PUT',
                'anggaran_rekening_id' => $rekSppdKec->id,
                'bulan_anggaran' => 10,
                'tanggal_transaksi' => '2026-10-19',
                'uraian' => 'Perjadin Koordinasi Kecamatan',
                'nama_penerima' => 'Teguh Rahayu',
                'golongan_asn' => 'NON_ASN',
                'items' => [
                    ['nama_barang' => 'Uang Transpor Lokal', 'volume' => 1, 'satuan' => 'Kegiatan', 'harga_satuan' => 70000],
                ],
                'files' => [UploadedFile::fake()->create('nota.pdf', 50, 'application/pdf')],
                'sppd_foto' => UploadedFile::fake()->image('berangkat.jpg'),
                'sppd_peserta' => [[
                    'pegawai_id' => $pegawai->id,
                    'tanggal_berangkat' => '2026-10-19',
                    'tanggal_pulang' => '2026-10-19',
                    'tujuan' => 'Kecamatan Tarogong Kidul',
                ]],
            ])
            ->assertOk();

        $this->assertDatabaseHas('kuitansi', [
            'id' => $kuitansiId,
            'unit_kerja_id' => $kelurahanA->id,
            'anggaran_rekening_id' => $rekSppdKec->id,
        ]);

        // 4. Submit -> memotong/mengunci pagu DPA Kecamatan
        $submitRes = $this->actingAs($bppKelA)
            ->postJson("/api/v1/receipts/{$kuitansiId}/submit");
        $this->assertSame(200, $submitRes->status(), $submitRes->getContent());
        $submitRes->assertJsonPath('data.status', 'MENUNGGU_PPTK');

        $this->assertDatabaseHas('anggaran_kas_bulanan', [
            'anggaran_rekening_id' => $rekSppdKec->id,
            'bulan' => 10,
            'terkunci_bulan' => '70000.00',
        ]);
    }

    public function test_skpd_admin_cannot_move_sppd_rekening_to_wrong_unit_direction_and_create_draft_guards_cross_unit(): void
    {
        [$kecamatan, $kelurahanA, $kelurahanB, $rekSppdKec, $rekAtkKec] = $this->seedUnitsAndRekening();

        $rekSppdKelA = AnggaranRekening::create([
            'unit_kerja_id' => $kelurahanA->id,
            'tahun_anggaran' => 2026,
            'kode_sub_kegiatan' => '7.01.02.2.01.03',
            'nama_sub_kegiatan' => 'SPPD Kelurahan A',
            'kode_rekening' => '5.1.02.04.01.0003',
            'nama_rekening' => 'Belanja Perjalanan Dinas Kelurahan A',
            'kategori_belanja' => 'B.4',
            'pagu_dpa' => 3000000,
        ]);

        $rekSppdKelB = AnggaranRekening::create([
            'unit_kerja_id' => $kelurahanB->id,
            'tahun_anggaran' => 2026,
            'kode_sub_kegiatan' => '7.01.02.2.01.04',
            'nama_sub_kegiatan' => 'SPPD Kelurahan B',
            'kode_rekening' => '5.1.02.04.01.0003',
            'nama_rekening' => 'Belanja Perjalanan Dinas Kelurahan B',
            'kategori_belanja' => 'B.4',
            'pagu_dpa' => 3000000,
        ]);

        $verifikator = User::factory()->create(['role' => 'VERIFIKATOR', 'unit_kerja_id' => $kecamatan->id]);

        $sppdKec = Kuitansi::create([
            'nomor_kuitansi' => 'KW-SPPD-KEC-01',
            'unit_kerja_id' => $kecamatan->id,
            'anggaran_rekening_id' => $rekSppdKec->id,
            'user_id' => $verifikator->id,
            'bulan_anggaran' => 10,
            'tanggal_transaksi' => '2026-10-19',
            'uraian' => 'SPPD Kecamatan',
            'nama_penerima' => 'Pegawai Kec',
            'nominal_bruto' => 100000,
            'total_pajak' => 0,
            'nominal_neto' => 100000,
            'status' => 'DRAFT',
        ]);

        // 1. Kecamatan -> Kelurahan ditolak 422 INVALID_REKENING_CROSS_UNIT
        $this->actingAs($verifikator)
            ->putJson("/api/v1/receipts/{$sppdKec->id}", [
                'anggaran_rekening_id' => $rekSppdKelA->id,
                'bulan_anggaran' => 10,
                'tanggal_transaksi' => '2026-10-19',
                'uraian' => 'Pindah ke Kel A',
                'nama_penerima' => 'Pegawai Kec',
                'items' => [['nama_barang' => 'Transpor', 'volume' => 1, 'satuan' => 'Keg', 'harga_satuan' => 100000]],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_REKENING_CROSS_UNIT');

        $sppdKelA = Kuitansi::create([
            'nomor_kuitansi' => 'KW-SPPD-KELA-01',
            'unit_kerja_id' => $kelurahanA->id,
            'anggaran_rekening_id' => $rekSppdKelA->id,
            'user_id' => $verifikator->id,
            'bulan_anggaran' => 10,
            'tanggal_transaksi' => '2026-10-19',
            'uraian' => 'SPPD Kel A',
            'nama_penerima' => 'Pegawai Kel A',
            'nominal_bruto' => 100000,
            'total_pajak' => 0,
            'nominal_neto' => 100000,
            'status' => 'DRAFT',
        ]);

        // 2. Kelurahan A -> Kelurahan B ditolak 422 INVALID_REKENING_CROSS_UNIT
        $this->actingAs($verifikator)
            ->putJson("/api/v1/receipts/{$sppdKelA->id}", [
                'anggaran_rekening_id' => $rekSppdKelB->id,
                'bulan_anggaran' => 10,
                'tanggal_transaksi' => '2026-10-19',
                'uraian' => 'Pindah ke Kel B',
                'nama_penerima' => 'Pegawai Kel A',
                'items' => [['nama_barang' => 'Transpor', 'volume' => 1, 'satuan' => 'Keg', 'harga_satuan' => 100000]],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_REKENING_CROSS_UNIT');

        // 3. SPPD Kelurahan A -> SPPD Kecamatan tetap diizinkan (200)
        $this->actingAs($verifikator)
            ->putJson("/api/v1/receipts/{$sppdKelA->id}", [
                'anggaran_rekening_id' => $rekSppdKec->id,
                'bulan_anggaran' => 10,
                'tanggal_transaksi' => '2026-10-19',
                'uraian' => 'Pindah ke SPPD Kec',
                'nama_penerima' => 'Pegawai Kel A',
                'items' => [['nama_barang' => 'Transpor', 'volume' => 1, 'satuan' => 'Keg', 'harga_satuan' => 100000]],
            ])
            ->assertOk();

        // 4. ReceiptService::createDraft() menolak lintas unit non-SPPD
        $this->expectException(ValidationException::class);
        app(ReceiptService::class)->createDraft([
            'unit_kerja_id' => $kelurahanA->id,
            'anggaran_rekening_id' => $rekAtkKec->id,
            'bulan_anggaran' => 10,
            'tanggal_transaksi' => '2026-10-19',
            'uraian' => 'ATK Lintas Unit',
            'nama_penerima' => 'Toko',
            'items' => [['nama_barang' => 'Kertas', 'volume' => 1, 'satuan' => 'Rim', 'harga_satuan' => 50000]],
        ], [], $verifikator);
    }
}
