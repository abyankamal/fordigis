<?php

namespace Tests\Feature\Budget;

use App\Models\AnggaranRekening;
use App\Models\Kuitansi;
use App\Models\MasterRekapBelanjaOperasi;
use App\Models\PptkSubkegiatanAssignment;
use App\Models\RekapBelanjaOperasiRekening;
use App\Models\UnitKerja;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class RekapBelanjaOperasiReportAndExportTest extends TestCase
{
    use RefreshDatabase;

    private UnitKerja $kecamatan;

    private UnitKerja $kelurahan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kecamatan = UnitKerja::create([
            'kode_unit' => 'KEC-TK',
            'nama_unit' => 'Kecamatan Tarogong Kidul',
            'tipe' => 'KECAMATAN',
        ]);

        $this->kelurahan = UnitKerja::create([
            'kode_unit' => 'KEL-A',
            'nama_unit' => 'Kelurahan A',
            'tipe' => 'KELURAHAN',
        ]);
    }

    public function test_report_aggregates_leaf_only_unmapped_and_sp2d_realisasi_only(): void
    {
        $bp = User::factory()->create(['role' => 'BP', 'unit_kerja_id' => $this->kecamatan->id]);

        $pos = MasterRekapBelanjaOperasi::create([
            'kode' => 'OP-01',
            'nama' => '=SUM(A1:A2) Belanja ATK',
            'urutan' => 1,
        ]);

        RekapBelanjaOperasiRekening::create([
            'master_rekap_id' => $pos->id,
            'kode_rekening' => '5.1.02.01.01.0001',
        ]);

        // Header row (is_leaf = false) harus diabaikan
        AnggaranRekening::create([
            'unit_kerja_id' => $this->kecamatan->id,
            'kode_sub_kegiatan' => '7.01.01.2.01.01',
            'nama_sub_kegiatan' => 'Sub Kegiatan A',
            'kode_rekening' => '5.1.02.01.01',
            'nama_rekening' => 'Header ATK',
            'pagu_murni' => 99999999,
            'pagu_perubahan' => 99999999,
            'kategori_belanja' => 'B.1',
            'is_leaf' => false,
        ]);

        $rekMapped = AnggaranRekening::create([
            'unit_kerja_id' => $this->kecamatan->id,
            'kode_sub_kegiatan' => '7.01.01.2.01.01',
            'nama_sub_kegiatan' => 'Sub Kegiatan A',
            'kode_rekening' => '5.1.02.01.01.0001',
            'nama_rekening' => 'Belanja ATK',
            'pagu_murni' => 10000000,
            'pagu_perubahan' => 10000000,
            'kategori_belanja' => 'B.1',
            'is_leaf' => true,
        ]);

        // Rekening 5.1.* belum dipetakan -> masuk "Belum Dipetakan"
        AnggaranRekening::create([
            'unit_kerja_id' => $this->kelurahan->id,
            'kode_sub_kegiatan' => '7.01.01.2.01.02',
            'nama_sub_kegiatan' => 'Sub Kegiatan Kel',
            'kode_rekening' => '5.1.02.02.01.0001',
            'nama_rekening' => 'Belanja Jasa',
            'pagu_murni' => 5000000,
            'pagu_perubahan' => 5000000,
            'kategori_belanja' => 'B.2',
            'is_leaf' => true,
        ]);

        // Kuitansi SELESAI_SP2D (masuk Realisasi)
        Kuitansi::create([
            'nomor_kuitansi' => 'KWT-001',
            'unit_kerja_id' => $this->kecamatan->id,
            'anggaran_rekening_id' => $rekMapped->id,
            'user_id' => $bp->id,
            'pptk_id' => $bp->id,
            'created_by' => $bp->id,
            'tanggal_transaksi' => '2026-02-10',
            'bulan_anggaran' => 2,
            'uraian' => 'Beli Kertas',
            'nama_penerima' => 'Toko ATK',
            'nominal_bruto' => 2500000,
            'nominal_neto' => 2500000,
            'status' => 'SELESAI_SP2D',
        ]);

        // Kuitansi LOLOS_VERIFIKASI (TIDAK masuk Realisasi)
        Kuitansi::create([
            'nomor_kuitansi' => 'KWT-002',
            'unit_kerja_id' => $this->kecamatan->id,
            'anggaran_rekening_id' => $rekMapped->id,
            'user_id' => $bp->id,
            'pptk_id' => $bp->id,
            'created_by' => $bp->id,
            'tanggal_transaksi' => '2026-02-15',
            'bulan_anggaran' => 2,
            'uraian' => 'Belum SP2D',
            'nama_penerima' => 'Toko ATK',
            'nominal_bruto' => 1000000,
            'nominal_neto' => 1000000,
            'status' => 'LOLOS_VERIFIKASI',
        ]);

        $res = $this->actingAs($bp)->getJson('/api/v1/rekap-belanja-operasi');
        $res->assertOk()
            ->assertJsonPath('data.summary.total_pagu_tahunan', 15000000)
            ->assertJsonPath('data.summary.total_realisasi_sp2d', 2500000)
            ->assertJsonPath('data.summary.total_sisa_anggaran', 12500000);

        $rows = collect($res->json('data.rows'));
        $this->assertCount(2, $rows);
        $this->assertNotNull($rows->firstWhere('kode', 'UNMAPPED'));

        // Drill-down pos
        $drillRes = $this->actingAs($bp)->getJson("/api/v1/rekap-belanja-operasi/drilldown?pos_key={$pos->id}");
        $drillRes->assertOk()
            ->assertJsonCount(1, 'data.rekenings')
            ->assertJsonCount(1, 'data.kuitansi');

        // Export Excel & sanitasi formula injection
        $xlsxRes = $this->actingAs($bp)->get('/api/v1/rekap-belanja-operasi/export?format=xlsx');
        $xlsxRes->assertOk();
        $tmpPath = sys_get_temp_dir().'/rekap-test-'.uniqid().'.xlsx';
        file_put_contents($tmpPath, $xlsxRes->streamedContent());
        $spreadsheet = IOFactory::load($tmpPath);
        @unlink($tmpPath);
        $this->assertSame("'=SUM(A1:A2) Belanja ATK", $spreadsheet->getActiveSheet()->getCell('C5')->getValue());

        // Export PDF
        $pdfRes = $this->actingAs($bp)->get('/api/v1/rekap-belanja-operasi/export?format=pdf');
        $pdfRes->assertOk();
        $this->assertStringStartsWith('%PDF-', $pdfRes->getContent());
    }

    public function test_kelurahan_bpp_is_scoped_to_own_unit_kerja(): void
    {
        $bpp = User::factory()->create(['role' => 'BPP', 'unit_kerja_id' => $this->kelurahan->id]);

        AnggaranRekening::create([
            'unit_kerja_id' => $this->kecamatan->id,
            'kode_sub_kegiatan' => '7.01.01.2.01.01',
            'nama_sub_kegiatan' => 'Sub Kec',
            'kode_rekening' => '5.1.02.01.01.0001',
            'nama_rekening' => 'ATK Kec',
            'pagu_murni' => 20000000,
            'pagu_perubahan' => 20000000,
            'kategori_belanja' => 'B.1',
            'is_leaf' => true,
        ]);

        AnggaranRekening::create([
            'unit_kerja_id' => $this->kelurahan->id,
            'kode_sub_kegiatan' => '7.01.01.2.01.02',
            'nama_sub_kegiatan' => 'Sub Kel',
            'kode_rekening' => '5.1.02.01.01.0002',
            'nama_rekening' => 'ATK Kel',
            'pagu_murni' => 3000000,
            'pagu_perubahan' => 3000000,
            'kategori_belanja' => 'B.1',
            'is_leaf' => true,
        ]);

        // BPP mencoba filter unit_kerja_id milik kecamatan -> tetap terkunci ke kelurahan
        $res = $this->actingAs($bpp)->getJson("/api/v1/rekap-belanja-operasi?unit_kerja_id={$this->kecamatan->id}");
        $res->assertOk()
            ->assertJsonPath('data.summary.total_pagu_tahunan', 3000000);
    }

    public function test_date_range_filters_realisasi_and_drilldown_accurately(): void
    {
        $bp = User::factory()->create(['role' => 'BP', 'unit_kerja_id' => $this->kecamatan->id]);

        $pos = MasterRekapBelanjaOperasi::create([
            'kode' => 'OP-02',
            'nama' => 'Belanja Bahan',
            'urutan' => 1,
        ]);

        RekapBelanjaOperasiRekening::create([
            'master_rekap_id' => $pos->id,
            'kode_rekening' => '5.1.02.01.01.0012',
        ]);

        $rek = AnggaranRekening::create([
            'unit_kerja_id' => $this->kecamatan->id,
            'kode_sub_kegiatan' => '7.01.01.2.01.01',
            'nama_sub_kegiatan' => 'Sub Kegiatan A',
            'kode_rekening' => '5.1.02.01.01.0012',
            'nama_rekening' => 'Belanja Bahan',
            'pagu_murni' => 10000000,
            'pagu_perubahan' => 10000000,
            'kategori_belanja' => 'B.1',
            'is_leaf' => true,
        ]);

        Kuitansi::create([
            'nomor_kuitansi' => 'KWT-JAN',
            'unit_kerja_id' => $this->kecamatan->id,
            'anggaran_rekening_id' => $rek->id,
            'user_id' => $bp->id,
            'pptk_id' => $bp->id,
            'created_by' => $bp->id,
            'tanggal_transaksi' => '2026-01-10',
            'bulan_anggaran' => 1,
            'uraian' => 'Transaksi Awal Januari',
            'nama_penerima' => 'Toko A',
            'nominal_bruto' => 1000000,
            'nominal_neto' => 1000000,
            'status' => 'SELESAI_SP2D',
        ]);

        Kuitansi::create([
            'nomor_kuitansi' => 'KWT-MID',
            'unit_kerja_id' => $this->kecamatan->id,
            'anggaran_rekening_id' => $rek->id,
            'user_id' => $bp->id,
            'pptk_id' => $bp->id,
            'created_by' => $bp->id,
            'tanggal_transaksi' => '2026-02-15',
            'bulan_anggaran' => 2,
            'uraian' => 'Transaksi Pertengahan Februari',
            'nama_penerima' => 'Toko B',
            'nominal_bruto' => 3000000,
            'nominal_neto' => 3000000,
            'status' => 'SELESAI_SP2D',
        ]);

        Kuitansi::create([
            'nomor_kuitansi' => 'KWT-LATE',
            'unit_kerja_id' => $this->kecamatan->id,
            'anggaran_rekening_id' => $rek->id,
            'user_id' => $bp->id,
            'pptk_id' => $bp->id,
            'created_by' => $bp->id,
            'tanggal_transaksi' => '2026-02-28',
            'bulan_anggaran' => 2,
            'uraian' => 'Transaksi Akhir Februari',
            'nama_penerima' => 'Toko C',
            'nominal_bruto' => 2000000,
            'nominal_neto' => 2000000,
            'status' => 'SELESAI_SP2D',
        ]);

        $res = $this->actingAs($bp)->getJson('/api/v1/rekap-belanja-operasi?tanggal_dari=2026-02-01&tanggal_sampai=2026-02-20');
        $res->assertOk()
            ->assertJsonPath('data.summary.total_realisasi_sp2d', 3000000)
            ->assertJsonPath('data.summary.tanggal_dari', '2026-02-01')
            ->assertJsonPath('data.summary.tanggal_sampai', '2026-02-20');

        $drillRes = $this->actingAs($bp)->getJson("/api/v1/rekap-belanja-operasi/drilldown?pos_key={$pos->id}&tanggal_dari=2026-02-01&tanggal_sampai=2026-02-20");
        $drillRes->assertOk()
            ->assertJsonCount(1, 'data.kuitansi')
            ->assertJsonPath('data.kuitansi.0.nomor_kuitansi', 'KWT-MID');
    }

    public function test_kelurahan_pptk_is_scoped_to_assigned_subkegiatan_and_unlinked_user_fails_closed(): void
    {
        $kelurahan = UnitKerja::where('tipe', 'KELURAHAN')->firstOrFail();

        AnggaranRekening::create([
            'unit_kerja_id' => $kelurahan->id,
            'kode_sub_kegiatan' => '7.01.03.2.02.0002',
            'nama_sub_kegiatan' => 'Subkegiatan Sarpras',
            'kode_rekening' => '5.1.02.01.01.0024',
            'nama_rekening' => 'ATK Sarpras',
            'pagu_murni' => 4000000,
            'pagu_perubahan' => 4000000,
            'kategori_belanja' => 'B.1',
            'is_leaf' => true,
        ]);

        AnggaranRekening::create([
            'unit_kerja_id' => $kelurahan->id,
            'kode_sub_kegiatan' => '7.01.03.2.02.0003',
            'nama_sub_kegiatan' => 'Subkegiatan Pemberdayaan',
            'kode_rekening' => '5.1.02.01.01.0025',
            'nama_rekening' => 'ATK Pemberdayaan',
            'pagu_murni' => 6000000,
            'pagu_perubahan' => 6000000,
            'kategori_belanja' => 'B.1',
            'is_leaf' => true,
        ]);

        $pptkKel = User::factory()->create([
            'role' => 'PPTK_KEL',
            'unit_kerja_id' => $kelurahan->id,
        ]);
        PptkSubkegiatanAssignment::create([
            'unit_kerja_id' => $kelurahan->id,
            'user_id' => $pptkKel->id,
            'kode_sub_kegiatan' => '7.01.03.2.02.0002',
            'tahun_anggaran' => (int) date('Y'),
        ]);

        $this->actingAs($pptkKel)
            ->getJson('/api/v1/rekap-belanja-operasi')
            ->assertOk()
            ->assertJsonPath('data.summary.total_pagu_tahunan', 4000000);

        $unlinkedBpp = User::factory()->create([
            'role' => 'BPP',
            'unit_kerja_id' => null,
        ]);

        $this->actingAs($unlinkedBpp)
            ->getJson('/api/v1/rekap-belanja-operasi')
            ->assertOk()
            ->assertJsonPath('data.summary.total_pagu_tahunan', 0);
    }

    public function test_kelurahan_kuitansi_on_shared_kecamatan_rekening_does_not_leak_into_kecamatan_scope(): void
    {
        $bp = User::factory()->create(['role' => 'BP', 'unit_kerja_id' => $this->kecamatan->id]);

        $rekeningKec = AnggaranRekening::create([
            'unit_kerja_id' => $this->kecamatan->id,
            'tahun_anggaran' => 2026,
            'kode_sub_kegiatan' => '7.01.01.2.01.01',
            'nama_sub_kegiatan' => 'Sub Kegiatan Kecamatan',
            'kode_rekening' => '5.1.02.04.01.0001',
            'nama_rekening' => 'Belanja Perjalanan Dinas Dalam Negeri',
            'pagu_tahunan' => 5_000_000,
            'is_leaf' => true,
        ]);

        Kuitansi::create([
            'unit_kerja_id' => $this->kecamatan->id,
            'anggaran_rekening_id' => $rekeningKec->id,
            'user_id' => $bp->id,
            'kode_sub_kegiatan' => $rekeningKec->kode_sub_kegiatan,
            'kode_rekening' => $rekeningKec->kode_rekening,
            'nomor_kuitansi' => 'KWT-KEC-001',
            'uraian' => 'SPPD Kecamatan',
            'nama_penerima' => 'Penerima Kecamatan',
            'tanggal_transaksi' => '2026-04-10',
            'bulan_anggaran' => 4,
            'nominal_bruto' => 1_000_000,
            'nominal_neto' => 1_000_000,
            'status' => 'SELESAI_SP2D',
        ]);

        Kuitansi::create([
            'unit_kerja_id' => $this->kelurahan->id,
            'anggaran_rekening_id' => $rekeningKec->id,
            'user_id' => $bp->id,
            'kode_sub_kegiatan' => $rekeningKec->kode_sub_kegiatan,
            'kode_rekening' => $rekeningKec->kode_rekening,
            'nomor_kuitansi' => 'KWT-KEL-001',
            'uraian' => 'SPPD Kelurahan on Kecamatan B.4',
            'nama_penerima' => 'Penerima Kelurahan',
            'tanggal_transaksi' => '2026-04-15',
            'bulan_anggaran' => 4,
            'nominal_bruto' => 2_500_000,
            'nominal_neto' => 2_500_000,
            'status' => 'SELESAI_SP2D',
        ]);

        $this->actingAs($bp)
            ->getJson("/api/v1/rekap-belanja-operasi?unit_kerja_id={$this->kecamatan->id}&tanggal_dari=2026-04-01&tanggal_sampai=2026-04-30")
            ->assertOk()
            ->assertJsonPath('data.summary.total_realisasi_sp2d', 1_000_000);

        $this->actingAs($bp)
            ->getJson("/api/v1/rekap-belanja-operasi/drilldown?pos_key=unmapped&unit_kerja_id={$this->kecamatan->id}&tanggal_dari=2026-04-01&tanggal_sampai=2026-04-30")
            ->assertOk()
            ->assertJsonCount(1, 'data.kuitansi');
    }

    public function test_inactive_master_rekap_is_excluded_from_report(): void
    {
        $bp = User::factory()->create(['role' => 'BP', 'unit_kerja_id' => $this->kecamatan->id]);

        $inactivePos = MasterRekapBelanjaOperasi::create([
            'kode' => 'OP-INACTIVE',
            'nama' => 'Pos Nonaktif',
            'urutan' => 1,
            'is_active' => false,
        ]);

        RekapBelanjaOperasiRekening::create([
            'master_rekap_id' => $inactivePos->id,
            'kode_rekening' => '5.1.02.01.01.0001',
        ]);

        AnggaranRekening::create([
            'unit_kerja_id' => $this->kecamatan->id,
            'tahun_anggaran' => 2026,
            'kode_sub_kegiatan' => '7.01.01.2.01.01',
            'nama_sub_kegiatan' => 'Sub Kegiatan A',
            'kode_rekening' => '5.1.02.01.01.0001',
            'nama_rekening' => 'Belanja ATK',
            'pagu_tahunan' => 2_000_000,
            'is_leaf' => true,
        ]);

        $response = $this->actingAs($bp)
            ->getJson('/api/v1/rekap-belanja-operasi?tanggal_dari=2026-04-01&tanggal_sampai=2026-04-30')
            ->assertOk();

        $response->assertJsonMissing(['kode' => 'OP-INACTIVE']);
    }

    public function test_cross_year_date_range_returns_422(): void
    {
        $bp = User::factory()->create(['role' => 'BP', 'unit_kerja_id' => $this->kecamatan->id]);

        $this->actingAs($bp)
            ->getJson('/api/v1/rekap-belanja-operasi?tanggal_dari=2025-11-01&tanggal_sampai=2026-02-28')
            ->assertStatus(422);

        $this->actingAs($bp)
            ->getJson('/api/v1/rekap-belanja-operasi/export?tanggal_dari=2025-11-01&tanggal_sampai=2026-02-28&format=xlsx')
            ->assertStatus(422);
    }

    public function test_inactive_pos_appears_in_unmapped_drilldown(): void
    {
        $bp = User::factory()->create(['role' => 'BP', 'unit_kerja_id' => $this->kecamatan->id]);

        $inactivePos = MasterRekapBelanjaOperasi::create([
            'kode' => 'OP-NONAKTIF',
            'nama' => 'Pos Nonaktif',
            'urutan' => 1,
            'is_active' => false,
        ]);

        RekapBelanjaOperasiRekening::create([
            'master_rekap_id' => $inactivePos->id,
            'kode_rekening' => '5.1.02.04.01.0001',
        ]);

        AnggaranRekening::create([
            'unit_kerja_id' => $this->kecamatan->id,
            'tahun_anggaran' => 2026,
            'kode_sub_kegiatan' => '7.01.01.2.01.0099',
            'nama_sub_kegiatan' => 'Perjadin Kecamatan',
            'kode_rekening' => '5.1.02.04.01.0001',
            'nama_rekening' => 'Belanja Perjalanan Dinas Biasa',
            'pagu_murni' => 5_000_000,
            'pagu_perubahan' => 5_000_000,
            'kategori_belanja' => 'B.4',
            'is_leaf' => true,
        ]);

        $drill = $this->actingAs($bp)
            ->getJson("/api/v1/rekap-belanja-operasi/drilldown?pos_key=unmapped&unit_kerja_id={$this->kecamatan->id}&bulan_dari=1&bulan_sampai=12")
            ->assertOk();

        $rekeningCodes = collect($drill->json('data.rekenings'))->pluck('kode_rekening')->all();
        $this->assertContains('5.1.02.04.01.0001', $rekeningCodes);
    }
}
