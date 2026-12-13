<?php

namespace Tests\Feature\Audit;

use App\Models\AnggaranKasBulanan;
use App\Models\AnggaranRekening;
use App\Models\Kuitansi;
use App\Models\KuitansiRiwayat;
use App\Models\KuitansiSppdPeserta;
use App\Models\Pegawai;
use App\Models\SppdAssignment;
use App\Models\SppdPeserta;
use App\Models\UnitKerja;
use App\Models\User;
use App\Services\RakImporterService;
use Database\Seeders\UnitKerjaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;
use ZipArchive;

class RemediationRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(UnitKerjaSeeder::class);
    }

    public function test_password_update_rotates_remember_token(): void
    {
        $unit = UnitKerja::first();
        $user = User::factory()->create([
            'unit_kerja_id' => $unit->id,
            'role' => 'PPK',
            'remember_token' => 'stale-remember-token',
        ]);

        $response = $this->actingAs($user)->put('/password', [
            'current_password' => 'password',
            'password' => 'NewSecurePass123!',
            'password_confirmation' => 'NewSecurePass123!',
        ]);

        $response->assertRedirect();
        $user->refresh();
        $this->assertNotSame('stale-remember-token', $user->remember_token);
        $this->assertNotEmpty($user->remember_token);
    }

    public function test_bp_blocked_from_updating_pegawai_in_kelurahan(): void
    {
        $kecamatan = UnitKerja::where('kode_unit', '7.01.0.00.0.00.41.0000')->first() ?? UnitKerja::first();
        $kelurahan = UnitKerja::where('id', '!=', $kecamatan->id)->first();

        $bp = User::factory()->create([
            'unit_kerja_id' => $kecamatan->id,
            'role' => 'BP',
        ]);

        $kelurahanPegawai = Pegawai::create([
            'unit_kerja_id' => $kelurahan->id,
            'status_kepegawaian' => 'ASN',
            'nip' => '199001012020011001',
            'nama' => 'Pegawai Kelurahan Uji',
            'jabatan' => 'Staf',
            'is_active' => true,
        ]);

        $response = $this->actingAs($bp)->putJson("/api/v1/pegawai/{$kelurahanPegawai->id}", [
            'status_kepegawaian' => 'ASN',
            'nip' => '199001012020011001',
            'nama' => 'Pegawai Kelurahan Diubah BP',
            'jabatan' => 'Staf',
            'unit_kerja_id' => $kelurahan->id,
            'is_active' => true,
        ]);

        $response->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');
    }

    public function test_convert_to_kuitansi_rejects_foreign_unit_pegawai(): void
    {
        $units = UnitKerja::take(2)->get();
        $unitA = $units[0];
        $unitB = $units[1];

        $creatorA = User::factory()->create([
            'unit_kerja_id' => $unitA->id,
            'role' => 'BPP',
        ]);

        $rekeningA = AnggaranRekening::create([
            'unit_kerja_id' => $unitA->id,
            'tahun_anggaran' => 2026,
            'kode_sub_kegiatan' => '7.01.01.2.01.0001',
            'nama_sub_kegiatan' => 'Sub Kegiatan SPPD',
            'kode_rekening' => '5.1.02.04.01.0001',
            'nama_rekening' => 'Belanja Perjalanan Dinas Biasa',
            'kategori_belanja' => 'B.4',
            'pagu_perubahan' => 20000000,
            'rak_tahunan' => 20000000,
        ]);

        $foreignPegawai = Pegawai::create([
            'unit_kerja_id' => $unitB->id,
            'status_kepegawaian' => 'ASN',
            'nip' => '198801012015011002',
            'nama' => 'Pegawai Unit B',
            'jabatan' => 'Pelaksana',
            'is_active' => true,
        ]);

        $assignment = SppdAssignment::create([
            'unit_kerja_id' => $unitA->id,
            'user_id' => $creatorA->id,
            'nomor_surat_tugas' => '090/01/ST/2026',
            'maksud_perjalanan' => 'Rapat Koordinasi',
            'tempat_berangkat' => 'Garut',
            'tempat_tujuan' => 'Bandung',
            'pemberi_perintah_nama' => 'Camat Uji',
            'pemberi_perintah_jabatan' => 'Camat Tarogong Kidul',
            'tanggal_berangkat' => '2026-06-10',
            'tanggal_kembali' => '2026-06-11',
            'status' => 'DISETUJUI',
        ]);

        SppdPeserta::create([
            'sppd_assignment_id' => $assignment->id,
            'pegawai_id' => $foreignPegawai->id,
            'uang_harian' => 500000,
            'uang_transport' => 200000,
            'uang_penginapan' => 0,
            'uang_representasi' => 0,
        ]);

        $response = $this->actingAs($creatorA)->postJson("/api/v1/sppd-assignments/{$assignment->id}/convert-kuitansi", [
            'anggaran_rekening_id' => $rekeningA->id,
            'bulan_anggaran' => 6,
            'metode_pembayaran' => 'NON_TUNAI_IBC',
        ]);

        $response->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN')
            ->assertJsonPath('error.message', 'Anda tidak berwenang menugaskan pegawai dari unit kerja lain pada kuitansi SPPD.');
    }

    public function test_check_conflicts_redacts_foreign_unit_exclude_ids(): void
    {
        $units = UnitKerja::take(2)->get();
        $unitA = $units[0];
        $unitB = $units[1];

        $userA = User::factory()->create(['unit_kerja_id' => $unitA->id, 'role' => 'BPP']);
        $userB = User::factory()->create(['unit_kerja_id' => $unitB->id, 'role' => 'BPP']);

        $rekeningB = AnggaranRekening::create([
            'unit_kerja_id' => $unitB->id,
            'tahun_anggaran' => 2026,
            'kode_sub_kegiatan' => '7.01.01.2.01.0002',
            'nama_sub_kegiatan' => 'Sub B',
            'kode_rekening' => '5.1.02.04.01.0001',
            'nama_rekening' => 'Belanja SPPD',
            'kategori_belanja' => 'B.4',
            'pagu_perubahan' => 10000000,
            'rak_tahunan' => 10000000,
        ]);

        $pegawaiA = Pegawai::create([
            'unit_kerja_id' => $unitA->id,
            'status_kepegawaian' => 'ASN',
            'nip' => '199102022019011001',
            'nama' => 'Pegawai Bentrok',
            'jabatan' => 'Staf',
            'is_active' => true,
        ]);

        $foreignKuitansi = Kuitansi::create([
            'nomor_kuitansi' => 'KW-FOREIGN-001',
            'anggaran_rekening_id' => $rekeningB->id,
            'unit_kerja_id' => $unitB->id,
            'user_id' => $userB->id,
            'tahun_anggaran' => 2026,
            'bulan_anggaran' => 6,
            'tanggal_transaksi' => '2026-06-15',
            'nama_penerima' => 'Pegawai Bentrok',
            'nominal_bruto' => 1000000,
            'nominal_neto' => 1000000,
            'metode_pembayaran' => 'NON_TUNAI_IBC',
            'uraian' => 'SPPD Luar',
            'status' => 'DRAFT',
        ]);

        KuitansiSppdPeserta::create([
            'kuitansi_id' => $foreignKuitansi->id,
            'pegawai_id' => $pegawaiA->id,
            'tanggal_berangkat' => '2026-06-15',
            'tanggal_pulang' => '2026-06-16',
        ]);

        $response = $this->actingAs($userA)->postJson('/api/v1/sppd-assignments/check-conflicts', [
            'exclude_kuitansi_id' => $foreignKuitansi->id,
            'tanggal_berangkat' => '2026-06-15',
            'tanggal_kembali' => '2026-06-16',
            'peserta' => [
                [
                    'pegawai_id' => $pegawaiA->id,
                    'tanggal_berangkat' => '2026-06-15',
                    'tanggal_kembali' => '2026-06-16',
                ],
            ],
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.has_conflicts', true);
    }

    public function test_revisi_minor_sppd_update_rejects_overlapping_schedule_with_422(): void
    {
        $unit = UnitKerja::first();
        $user = User::factory()->create(['unit_kerja_id' => $unit->id, 'role' => 'BPP']);

        $rekening = AnggaranRekening::create([
            'unit_kerja_id' => $unit->id,
            'tahun_anggaran' => 2026,
            'kode_sub_kegiatan' => '7.01.01.2.01.0003',
            'nama_sub_kegiatan' => 'Sub SPPD',
            'kode_rekening' => '5.1.02.04.01.0001',
            'nama_rekening' => 'Belanja SPPD',
            'kategori_belanja' => 'B.4',
            'pagu_perubahan' => 20000000,
            'rak_tahunan' => 20000000,
        ]);

        AnggaranKasBulanan::create([
            'anggaran_rekening_id' => $rekening->id,
            'bulan' => 6,
            'pagu_rak' => 10000000,
            'terrealisasi_bulan' => 0,
            'terkunci_bulan' => 0,
        ]);

        $pegawai = Pegawai::create([
            'unit_kerja_id' => $unit->id,
            'status_kepegawaian' => 'ASN',
            'nip' => '199203032020011003',
            'nama' => 'Pegawai SPPD',
            'jabatan' => 'Staf',
            'is_active' => true,
        ]);

        $existing = Kuitansi::create([
            'nomor_kuitansi' => 'KW-EX-001',
            'anggaran_rekening_id' => $rekening->id,
            'unit_kerja_id' => $unit->id,
            'user_id' => $user->id,
            'tahun_anggaran' => 2026,
            'bulan_anggaran' => 6,
            'tanggal_transaksi' => '2026-06-20',
            'nama_penerima' => 'Pegawai SPPD',
            'nominal_bruto' => 500000,
            'nominal_neto' => 500000,
            'metode_pembayaran' => 'NON_TUNAI_IBC',
            'uraian' => 'SPPD 1',
            'status' => 'MENUNGGU_VERIFIKASI',
        ]);

        KuitansiSppdPeserta::create([
            'kuitansi_id' => $existing->id,
            'pegawai_id' => $pegawai->id,
            'tanggal_berangkat' => '2026-06-20',
            'tanggal_pulang' => '2026-06-21',
        ]);

        $revisi = Kuitansi::create([
            'nomor_kuitansi' => 'KW-REV-001',
            'anggaran_rekening_id' => $rekening->id,
            'unit_kerja_id' => $unit->id,
            'user_id' => $user->id,
            'tahun_anggaran' => 2026,
            'bulan_anggaran' => 6,
            'tanggal_transaksi' => '2026-06-25',
            'nama_penerima' => 'Pegawai SPPD',
            'nominal_bruto' => 500000,
            'nominal_neto' => 500000,
            'metode_pembayaran' => 'NON_TUNAI_IBC',
            'uraian' => 'SPPD Revisi Minor',
            'status' => 'REVISI_MINOR',
        ]);

        $revisi->items()->create([
            'nama_barang' => 'Uang Harian',
            'volume' => 1,
            'satuan' => 'OH',
            'harga_satuan' => 500000,
            'total_harga' => 500000,
        ]);

        $response = $this->actingAs($user)->postJson("/api/v1/receipts/{$revisi->id}", [
            '_method' => 'PUT',
            'anggaran_rekening_id' => $rekening->id,
            'bulan_anggaran' => 6,
            'tanggal_transaksi' => '2026-06-20',
            'nama_penerima' => 'Pegawai SPPD',
            'metode_pembayaran' => 'NON_TUNAI_IBC',
            'uraian_belanja' => 'SPPD Revisi Minor',
            'items' => [
                ['nama_barang' => 'Uang Harian', 'volume' => 1, 'satuan' => 'OH', 'harga_satuan' => 500000],
            ],
            'sppd_peserta_synced' => '1',
            'sppd_peserta' => [
                [
                    'pegawai_id' => $pegawai->id,
                    'tanggal_berangkat' => '2026-06-20',
                    'tanggal_pulang' => '2026-06-21',
                ],
            ],
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'SPPD_SCHEDULE_CONFLICT');
    }

    public function test_empty_query_param_month_succeeds(): void
    {
        $unit = UnitKerja::first();
        $user = User::factory()->create(['unit_kerja_id' => $unit->id, 'role' => 'BPP']);

        $this->actingAs($user)
            ->getJson('/api/v1/receipts?month=')
            ->assertStatus(200);

        $this->actingAs($user)
            ->getJson('/api/v1/budget/sub-activities?month=')
            ->assertStatus(200);
    }

    public function test_over_18_digit_route_id_returns_404(): void
    {
        $unit = UnitKerja::first();
        $user = User::factory()->create(['unit_kerja_id' => $unit->id, 'role' => 'BPP']);

        $this->actingAs($user)
            ->getJson('/api/v1/receipts/9999999999999999999')
            ->assertStatus(404);
    }

    public function test_check_sla_breach_command_deduplicates_audit_log(): void
    {
        $unit = UnitKerja::first();
        $user = User::factory()->create(['unit_kerja_id' => $unit->id, 'role' => 'BPP']);

        $rekening = AnggaranRekening::create([
            'unit_kerja_id' => $unit->id,
            'tahun_anggaran' => 2026,
            'kode_sub_kegiatan' => '7.01.01.2.01.0004',
            'nama_sub_kegiatan' => 'Sub SLA',
            'kode_rekening' => '5.1.02.01.01.0024',
            'nama_rekening' => 'ATK',
            'kategori_belanja' => 'B.1',
            'pagu_perubahan' => 5000000,
            'rak_tahunan' => 5000000,
        ]);

        $kuitansi = Kuitansi::create([
            'nomor_kuitansi' => 'KW-SLA-001',
            'anggaran_rekening_id' => $rekening->id,
            'unit_kerja_id' => $unit->id,
            'user_id' => $user->id,
            'tahun_anggaran' => 2026,
            'bulan_anggaran' => 6,
            'tanggal_transaksi' => '2026-06-01',
            'nama_penerima' => 'Toko ATK',
            'nominal_bruto' => 100000,
            'nominal_neto' => 100000,
            'metode_pembayaran' => 'NON_TUNAI_IBC',
            'uraian' => 'Uji SLA',
            'status' => 'REVISI_MINOR',
            'tenggat_sla' => Carbon::now()->subDays(2),
        ]);

        $this->artisan('sitaliti:check-sla')->assertExitCode(0);
        $this->artisan('sitaliti:check-sla')->assertExitCode(0);

        $count = KuitansiRiwayat::where('kuitansi_id', $kuitansi->id)
            ->where('action', 'SLA_BREACHED')
            ->count();

        $this->assertSame(1, $count);
    }

    public function test_rak_importer_handles_inline_str_cells(): void
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setCellValue('A4', 'PLACEHOLDER_UNIT');
        $sheet->setCellValue('B4', 'Kecamatan Tarogong Kidul');
        $sheet->setCellValue('A5', '7.01.01.2.01.0099');
        $sheet->setCellValue('B5', 'Sub Kegiatan InlineStr');
        $sheet->setCellValue('A6', '5.1.02.01.01.0024');
        $sheet->setCellValue('B6', 'Belanja ATK InlineStr');
        $sheet->setCellValue('C6', 1200000);
        $sheet->setCellValue('E6', 1200000);

        $tmpPath = sys_get_temp_dir().'/rak-inlinestr-'.uniqid().'.xlsx';
        (new Xlsx($spreadsheet))->save($tmpPath);

        $zip = new ZipArchive;
        $zip->open($tmpPath);
        $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
        $sheetXml = preg_replace(
            '/<c r="A4"[^>]*>.*?<\/c>/',
            '<c r="A4" t="inlineStr"><is><t>7.01.0.00.0.00.41.0000</t></is></c>',
            $sheetXml
        );
        $zip->addFromString('xl/worksheets/sheet1.xml', $sheetXml);
        $zip->close();

        try {
            $importer = app(RakImporterService::class);
            $result = $importer->importFromFile($tmpPath);

            $this->assertGreaterThanOrEqual(1, $result['total_rekening'] ?? 0);
            $this->assertDatabaseHas('anggaran_rekening', [
                'kode_sub_kegiatan' => '7.01.01.2.01.0099',
                'kode_rekening' => '5.1.02.01.01.0024',
            ]);
        } finally {
            @unlink($tmpPath);
        }
    }

    public function test_daftar_nominatif_uses_paying_unit_bendahara_for_cross_unit_rekening(): void
    {
        $kecamatan = UnitKerja::where('kode_unit', '7.01.0.00.0.00.41.0000')->first() ?? UnitKerja::first();
        $kelurahan = UnitKerja::where('id', '!=', $kecamatan->id)->first();

        $kecamatan->update([
            'bendahara_nama' => 'Bendahara Kecamatan Uji',
            'bendahara_nip' => '198001012005012001',
        ]);
        $kelurahan->update([
            'bendahara_nama' => 'Bendahara Kelurahan Lain',
            'bendahara_nip' => '198501012010012002',
        ]);

        $creator = User::factory()->create(['unit_kerja_id' => $kelurahan->id, 'role' => 'PPTK_KEL']);

        $rekeningKecamatan = AnggaranRekening::create([
            'unit_kerja_id' => $kecamatan->id,
            'tahun_anggaran' => 2026,
            'kode_sub_kegiatan' => '7.01.01.2.01.0010',
            'nama_sub_kegiatan' => 'Sub Kecamatan',
            'kode_rekening' => '5.1.02.04.01.0001',
            'nama_rekening' => 'Belanja SPPD Kecamatan',
            'kategori_belanja' => 'B.4',
            'pagu_perubahan' => 10000000,
            'rak_tahunan' => 10000000,
        ]);

        $assignment = SppdAssignment::create([
            'unit_kerja_id' => $kelurahan->id,
            'anggaran_rekening_id' => $rekeningKecamatan->id,
            'user_id' => $creator->id,
            'nomor_surat_tugas' => '090/99/ST/2026',
            'maksud_perjalanan' => 'Koordinasi',
            'tempat_berangkat' => 'Garut',
            'tempat_tujuan' => 'Garut',
            'pemberi_perintah_nama' => 'Camat Uji',
            'pemberi_perintah_jabatan' => 'Camat Tarogong Kidul',
            'tanggal_berangkat' => '2026-06-10',
            'tanggal_kembali' => '2026-06-10',
            'status' => 'DRAFT',
        ]);

        $assignment->load(['unitKerja', 'rekening.unitKerja', 'kuitansi.rekening.unitKerja', 'peserta.pegawai']);

        $html = view('pdf.sppd.daftar-nominatif', [
            'assignment' => $assignment,
            'logoDataUri' => null,
            'terbilang' => new class
            {
                public function format(float $amount): string
                {
                    return (string) $amount;
                }
            },
        ])->render();

        $this->assertStringContainsString('Bendahara Kecamatan Uji', $html);
        $this->assertStringNotContainsString('Bendahara Kelurahan Lain', $html);
    }
}
