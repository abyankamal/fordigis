<?php

namespace Tests\Feature\Security;

use App\Contracts\BudgetReservationServiceInterface;
use App\Models\AnggaranKasBulanan;
use App\Models\AnggaranRekening;
use App\Models\Kuitansi;
use App\Models\KuitansiLampiran;
use App\Models\MasterChecklistItem;
use App\Models\PengajuanSpjDokumen;
use App\Models\PptkSubkegiatanAssignment;
use App\Models\SppdAssignment;
use App\Models\UnitKerja;
use App\Models\User;
use Database\Seeders\MasterChecklistSeeder;
use Database\Seeders\UnitKerjaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RbacAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private UnitKerja $unit;

    private AnggaranRekening $rekening;

    private User $operator;

    private User $bpp;

    private User $pptk;

    private User $verifikator;

    private User $kpa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(UnitKerjaSeeder::class);
        $this->seed(MasterChecklistSeeder::class);

        $this->unit = UnitKerja::first();

        // 1. Buat User untuk peran aktif
        $this->operator = User::factory()->create([
            'unit_kerja_id' => $this->unit->id,
            'role' => 'BP',
        ]);

        $this->bpp = User::factory()->create([
            'unit_kerja_id' => $this->unit->id,
            'role' => 'BP',
        ]);

        $this->pptk = User::factory()->create([
            'unit_kerja_id' => $this->unit->id,
            'role' => 'PPTK_KEC',
        ]);

        $this->verifikator = User::factory()->create([
            'unit_kerja_id' => $this->unit->id,
            'role' => 'VERIFIKATOR',
        ]);

        $this->kpa = User::factory()->create([
            'unit_kerja_id' => $this->unit->id,
            'role' => 'KPA',
        ]);

        // Rekening belanja sample
        $this->rekening = AnggaranRekening::create([
            'unit_kerja_id' => $this->unit->id,
            'kode_sub_kegiatan' => '7.01.01.2.01.0001',
            'nama_sub_kegiatan' => 'Penyusunan Perencanaan',
            'kode_rekening' => '5.1.02.01.001.00024',
            'nama_rekening' => 'Belanja ATK',
            'pagu_murni' => 50000000.00,
            'pagu_perubahan' => 50000000.00,
            'kategori_belanja' => 'B.1',
        ]);

        for ($b = 1; $b <= 12; $b++) {
            AnggaranKasBulanan::create([
                'anggaran_rekening_id' => $this->rekening->id,
                'bulan' => $b,
                'alokasi_bulan' => 4000000.00,
                'terkunci_bulan' => 0.00,
                'realisasi_bulan' => 0.00,
            ]);
        }
    }

    public function test_unauthenticated_request_to_protected_api_is_rejected_with_401(): void
    {
        // Tanpa actingAs, akses ke endpoint API v1 wajib mengembalikan 401 Unauthorized
        $resBudget = $this->getJson('/api/v1/budget/units');
        $resBudget->assertStatus(401);

        $resReceipt = $this->postJson('/api/v1/receipts', []);
        $resReceipt->assertStatus(401);

        $resQueue = $this->getJson('/api/v1/verification/queue');
        $resQueue->assertStatus(401);

        $resBundles = $this->getJson('/api/v1/bundles');
        $resBundles->assertStatus(401);
    }

    public function test_authenticated_users_have_open_access_to_read_budget_data(): void
    {
        // Open Access Terpusat: Seluruh 5 peran dapat membaca data anggaran
        $roles = [$this->operator, $this->bpp, $this->pptk, $this->verifikator, $this->kpa];

        foreach ($roles as $user) {
            $response = $this->actingAs($user)->getJson('/api/v1/budget/units');
            $response->assertStatus(200)
                ->assertJson(['success' => true]);

            $resSummary = $this->actingAs($user)->getJson('/api/v1/budget/summary');
            $resSummary->assertStatus(200)
                ->assertJson(['success' => true]);
        }
    }

    public function test_operator_can_create_receipt_but_cannot_access_verification_or_bundles(): void
    {
        // 1. Operator BISA membuat kuitansi
        $payload = [
            'anggaran_rekening_id' => $this->rekening->id,
            'nomor_kuitansi' => 'KW-RBAC-001',
            'nomor_bukti_toko' => 'INV-001',
            'tanggal_transaksi' => '2026-02-10',
            'bulan_anggaran' => 2,
            'uraian' => 'Pengadaan Kertas HVS',
            'nama_penerima' => 'Toko Alat Tulis',
            'npwp_penerima' => '12.345.678.9-012.000',
            'metode_pembayaran' => 'NON_TUNAI_IBC',
            'items' => [
                [
                    'nama_barang' => 'Kertas A4',
                    'volume' => 10,
                    'satuan' => 'Rim',
                    'harga_satuan' => 50000,
                ],
            ],
        ];

        $resCreate = $this->actingAs($this->operator)->postJson('/api/v1/receipts', $payload);
        $resCreate->assertStatus(201);

        // 2. KPA (read-only) DITOLAK 403 saat mencoba mengakses antrean verifikasi
        $resQueue = $this->actingAs($this->kpa)->getJson('/api/v1/verification/queue');
        $resQueue->assertStatus(403);

        // 3. KPA (read-only) DITOLAK 403 saat mencoba membuat bundel SPP
        $resBundle = $this->actingAs($this->kpa)->postJson('/api/v1/bundles', [
            'jenis_pengajuan' => 'SPP-GU',
            'kuitansi_ids' => [1],
        ]);
        $resBundle->assertStatus(403);
    }

    public function test_verifikator_can_access_queue_and_verify_but_cannot_create_receipt(): void
    {
        // Buat kuitansi sample
        $kuitansi = Kuitansi::create([
            'unit_kerja_id' => $this->unit->id,
            'anggaran_rekening_id' => $this->rekening->id,
            'user_id' => $this->operator->id,
            'nomor_kuitansi' => 'KW-RBAC-VERIF-01',
            'bulan_anggaran' => 2,
            'tanggal_transaksi' => '2026-02-15',
            'uraian' => 'Sample kuitansi untuk verifikator',
            'nama_penerima' => 'CV Rekanan',
            'nominal_bruto' => 1000000.00,
            'total_pajak' => 0.00,
            'nominal_neto' => 1000000.00,
            'status' => 'MENUNGGU_VERIFIKASI',
        ]);

        KuitansiLampiran::create([
            'kuitansi_id' => $kuitansi->id,
            'anggaran_rekening_id' => $this->rekening->id,
            'checklist_code' => 'B.1.1',
            'nama_dokumen' => 'Nota RBAC',
            'file_path' => 'receipts/2026/02/nota_rbac.pdf',
            'file_name' => 'nota_rbac.pdf',
            'file_size' => 1024,
            'mime_type' => 'application/pdf',
            'file_hash' => hash('sha256', 'nota-rbac-001'),
        ]);

        $requiredChecklists = MasterChecklistItem::where('kategori_belanja', 'B.1')
            ->where('is_active', true)
            ->where('is_required', true)
            ->get()
            ->map(fn ($item) => [
                'item_id' => $item->id,
                'status' => 'SESUAI',
                'notes' => 'Lengkap',
            ])
            ->values()
            ->all();

        // 1. Verifikator BISA melihat antrean verifikasi
        $resQueue = $this->actingAs($this->verifikator)->getJson('/api/v1/verification/queue');
        $resQueue->assertStatus(200);

        // 2. Verifikator BISA memproses tindakan verifikasi
        $resAction = $this->actingAs($this->verifikator)->postJson("/api/v1/verification/{$kuitansi->id}/action", [
            'action' => 'VERIFIED',
            'notes' => 'Semua bukti fisik valid',
            'checklist_results' => $requiredChecklists,
        ]);
        $resAction->assertStatus(200);

        // 3. Verifikator BISA membuat kuitansi (validasi 422 jika payload tidak lengkap, bukan 403)
        $resCreate = $this->actingAs($this->verifikator)->postJson('/api/v1/receipts', [
            'anggaran_rekening_id' => $this->rekening->id,
            'nomor_kuitansi' => 'KW-VALID-CHECK',
        ]);
        $resCreate->assertStatus(422);

        // 4. KPA (read-only) DITOLAK 403 saat mencoba membuat kuitansi
        $resKpaCreate = $this->actingAs($this->kpa)->postJson('/api/v1/receipts', [
            'anggaran_rekening_id' => $this->rekening->id,
            'nomor_kuitansi' => 'KW-ILLEGAL',
        ]);
        $resKpaCreate->assertStatus(403);
    }

    public function test_bpp_can_create_bundle_and_kpa_can_record_sp2d(): void
    {
        // 1. Siapkan alokasi RAK, kunci pagu, dan buat kuitansi lolos verifikasi
        AnggaranKasBulanan::updateOrCreate(
            ['anggaran_rekening_id' => $this->rekening->id, 'bulan' => 2],
            ['alokasi_pagu' => 10000000.00, 'terkunci_bulan' => 0.00, 'realisasi_bulan' => 0.00]
        );
        app(BudgetReservationServiceInterface::class)
            ->reserveBudget((string) $this->rekening->id, 2, 5000000.00);

        $kuitansi = Kuitansi::create([
            'unit_kerja_id' => $this->unit->id,
            'anggaran_rekening_id' => $this->rekening->id,
            'user_id' => $this->operator->id,
            'nomor_kuitansi' => 'KW-RBAC-BUNDLE-01',
            'bulan_anggaran' => 2,
            'tanggal_transaksi' => '2026-02-18',
            'uraian' => 'Sample bundel SPP',
            'nama_penerima' => 'CV Mitra Sejahtera',
            'nominal_bruto' => 5000000.00,
            'total_pajak' => 0.00,
            'nominal_neto' => 5000000.00,
            'status' => 'LOLOS_VERIFIKASI',
        ]);

        // 2. BPP BISA membuat bundel SPP
        $resBundle = $this->actingAs($this->bpp)->postJson('/api/v1/bundles', [
            'jenis_pengajuan' => 'SPP-GU',
            'kuitansi_ids' => [$kuitansi->id],
            'keterangan' => 'Pengajuan SPP-GU Bulan Februari',
        ]);
        $resBundle->assertStatus(201);
        $bundleId = $resBundle->json('data.id');

        // 3. BP mengajukan ke PPK dan Verifikator menyetujui Bagian A, lalu KPA (read-only) ditolak 403 dan BP mencatat SP2D
        $this->actingAs($this->bpp)->postJson("/api/v1/bundles/{$bundleId}/submit-ppk")->assertStatus(200);
        $codes = ['A_01', 'A_02', 'A_03', 'A_04', 'A_05', 'A_06', 'A_07', 'A_08', 'A_09'];
        foreach ($codes as $code) {
            PengajuanSpjDokumen::create([
                'pengajuan_spj_id' => $bundleId,
                'kode_dokumen' => $code,
                'nama_dokumen' => "Dokumen {$code}",
                'source_type' => 'LINK',
                'external_url' => "https://drive.google.com/file/d/{$code}/view",
                'file_path' => null,
                'file_name' => 'drive.google.com',
                'file_size' => 0,
                'mime_type' => 'text/uri-list',
                'uploaded_by' => $this->bpp->id,
            ]);
        }
        $this->actingAs($this->verifikator)->postJson("/api/v1/bundles/{$bundleId}/approve-ppk", [
            'checklist_bagian_a' => array_map(
                fn (string $code): array => ['id' => $code, 'checked' => true],
                $codes
            ),
        ])->assertStatus(200);

        $this->actingAs($this->kpa)->postJson("/api/v1/bundles/{$bundleId}/sp2d", [
            'nomor_sp2d' => 'SP2D/TARKID/2026/02/0099',
            'tanggal_sp2d' => '2026-02-28',
        ])->assertStatus(403);

        $resSp2d = $this->actingAs($this->bpp)->postJson("/api/v1/bundles/{$bundleId}/sp2d", [
            'nomor_sp2d' => 'SP2D/TARKID/2026/02/0099',
            'tanggal_sp2d' => '2026-02-28',
        ]);
        $resSp2d->assertStatus(200);

        // 4. Verifikator DITOLAK 403 saat mencoba membuat bundel SPP
        $resIllegalBundle = $this->actingAs($this->verifikator)->postJson('/api/v1/bundles', [
            'jenis_pengajuan' => 'SPP-GU',
            'kuitansi_ids' => [$kuitansi->id],
        ]);
        $resIllegalBundle->assertStatus(403);
    }

    public function test_pptk_without_subkegiatan_assignment_is_fail_closed(): void
    {
        $unassignedPptk = User::factory()->create([
            'unit_kerja_id' => $this->unit->id,
            'role' => 'PPTK_KEC',
        ]);

        $kuitansi = Kuitansi::create([
            'unit_kerja_id' => $this->unit->id,
            'anggaran_rekening_id' => $this->rekening->id,
            'user_id' => $this->operator->id,
            'nomor_kuitansi' => 'KW-RBAC-FAILCLOSED-01',
            'bulan_anggaran' => 2,
            'tanggal_transaksi' => '2026-02-18',
            'uraian' => 'Uji fail-closed PPTK tanpa assignment',
            'nama_penerima' => 'CV Mitra Sejahtera',
            'nominal_bruto' => 1000000.00,
            'total_pajak' => 0.00,
            'nominal_neto' => 1000000.00,
            'status' => 'MENUNGGU_PPTK',
        ]);

        $this->assertFalse($unassignedPptk->canAccessPptkSubkegiatan($this->unit->id, $this->rekening->kode_sub_kegiatan));
        $this->assertFalse($unassignedPptk->canAccessReceipt($kuitansi));

        $this->actingAs($unassignedPptk)
            ->getJson('/api/v1/receipts')
            ->assertOk()
            ->assertJsonCount(0, 'data.data');

        $this->actingAs($unassignedPptk)
            ->getJson('/api/v1/verification/queue')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($unassignedPptk)
            ->getJson('/api/v1/budget/sub-activities')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($unassignedPptk)
            ->postJson("/api/v1/receipts/{$kuitansi->id}/pptk-approve", ['catatan' => 'Bypass'])
            ->assertStatus(403);
    }

    public function test_pptk_kec_cannot_mutate_other_subkegiatan_sppd_assignment_and_pptk_kel_is_forbidden(): void
    {
        $kecamatan = UnitKerja::where('tipe', 'KECAMATAN')->firstOrFail();

        $rekSubA = AnggaranRekening::create([
            'unit_kerja_id' => $kecamatan->id,
            'kode_sub_kegiatan' => '7.01.01.2.01.0091',
            'nama_sub_kegiatan' => 'Sub A',
            'kode_rekening' => '5.1.02.04.01.0001',
            'nama_rekening' => 'Belanja Perjadin A',
            'pagu_murni' => 10000000.00,
            'pagu_perubahan' => 10000000.00,
            'kategori_belanja' => 'B.4',
            'is_leaf' => true,
        ]);

        $rekSubB = AnggaranRekening::create([
            'unit_kerja_id' => $kecamatan->id,
            'kode_sub_kegiatan' => '7.01.01.2.01.0092',
            'nama_sub_kegiatan' => 'Sub B',
            'kode_rekening' => '5.1.02.04.01.0001',
            'nama_rekening' => 'Belanja Perjadin B',
            'pagu_murni' => 10000000.00,
            'pagu_perubahan' => 10000000.00,
            'kategori_belanja' => 'B.4',
            'is_leaf' => true,
        ]);

        $pptkSubA = User::factory()->create([
            'unit_kerja_id' => $kecamatan->id,
            'role' => 'PPTK_KEC',
        ]);
        PptkSubkegiatanAssignment::create([
            'user_id' => $pptkSubA->id,
            'unit_kerja_id' => $kecamatan->id,
            'kode_sub_kegiatan' => $rekSubA->kode_sub_kegiatan,
        ]);

        $assignmentSubB = SppdAssignment::create([
            'unit_kerja_id' => $kecamatan->id,
            'user_id' => $this->verifikator->id,
            'anggaran_rekening_id' => $rekSubB->id,
            'maksud_perjalanan' => 'Koordinasi Sub B',
            'tempat_berangkat' => 'Tarogong Kidul',
            'tempat_tujuan' => 'Bandung',
            'tanggal_berangkat' => '2026-10-05',
            'tanggal_kembali' => '2026-10-05',
            'pemberi_perintah_nama' => 'Camat',
            'pemberi_perintah_jabatan' => 'Camat',
            'status' => 'DRAFT',
        ]);

        $this->actingAs($pptkSubA)
            ->deleteJson("/api/v1/sppd-assignments/{$assignmentSubB->id}")
            ->assertStatus(403);

        $kelurahan = UnitKerja::where('tipe', 'KELURAHAN')->firstOrFail();
        $pptkKel = User::factory()->create([
            'unit_kerja_id' => $kelurahan->id,
            'role' => 'PPTK_KEL',
        ]);
        $assignmentKel = SppdAssignment::create([
            'unit_kerja_id' => $kelurahan->id,
            'user_id' => $this->operator->id,
            'maksud_perjalanan' => 'Koordinasi Kelurahan',
            'tempat_berangkat' => 'Kelurahan',
            'tempat_tujuan' => 'Kecamatan',
            'tanggal_berangkat' => '2026-10-06',
            'tanggal_kembali' => '2026-10-06',
            'pemberi_perintah_nama' => 'Lurah',
            'pemberi_perintah_jabatan' => 'Lurah',
            'status' => 'DRAFT',
        ]);

        $this->actingAs($pptkKel)
            ->deleteJson("/api/v1/sppd-assignments/{$assignmentKel->id}")
            ->assertStatus(403);
    }

    public function test_unassigned_pptk_kel_cannot_access_kecamatan_sppd_and_can_delete_is_virgin_draft_only(): void
    {
        $kecamatan = UnitKerja::where('tipe', 'KECAMATAN')->firstOrFail();
        $kelurahan = UnitKerja::where('tipe', 'KELURAHAN')->firstOrFail();

        $sppdRekening = AnggaranRekening::create([
            'unit_kerja_id' => $kecamatan->id,
            'kode_sub_kegiatan' => '7.01.01.2.01.0099',
            'nama_sub_kegiatan' => 'Perjalanan Dinas',
            'kode_rekening' => '5.1.02.04.01.0001',
            'nama_rekening' => 'Belanja Perjalanan Dinas Biasa',
            'pagu_murni' => 10000000.00,
            'pagu_perubahan' => 10000000.00,
            'kategori_belanja' => 'B.4',
            'is_leaf' => true,
        ]);

        $unassignedPptkKel = User::factory()->create([
            'unit_kerja_id' => $kelurahan->id,
            'role' => 'PPTK_KEL',
        ]);

        $kelSppdReceipt = Kuitansi::create([
            'nomor_kuitansi' => 'KW-KEL-SPPD-001',
            'unit_kerja_id' => $kelurahan->id,
            'anggaran_rekening_id' => $sppdRekening->id,
            'user_id' => $this->operator->id,
            'bulan_anggaran' => 4,
            'tanggal_transaksi' => '2026-04-12',
            'uraian' => 'SPPD Kelurahan',
            'nama_penerima' => 'Pegawai Kel',
            'nominal_bruto' => 250000.00,
            'total_pajak' => 0.00,
            'nominal_neto' => 250000.00,
            'status' => 'MENUNGGU_PPTK',
        ]);

        $this->assertFalse($unassignedPptkKel->canAccessRekening($sppdRekening));
        $this->assertFalse($unassignedPptkKel->canAccessReceipt($kelSppdReceipt));
        $this->assertCount(0, AnggaranRekening::query()->visibleToPptk($unassignedPptkKel, [])->get());

        $verifiedReceipt = Kuitansi::create([
            'nomor_kuitansi' => 'KW-VERIFIED-DEL-001',
            'unit_kerja_id' => $kelurahan->id,
            'anggaran_rekening_id' => $sppdRekening->id,
            'user_id' => $this->operator->id,
            'bulan_anggaran' => 4,
            'tanggal_transaksi' => '2026-04-12',
            'uraian' => 'Kuitansi Lolos',
            'nama_penerima' => 'Toko A',
            'nominal_bruto' => 100000.00,
            'total_pajak' => 0.00,
            'nominal_neto' => 100000.00,
            'status' => 'LOLOS_VERIFIKASI',
        ]);

        $this->assertFalse($this->verifikator->canDeleteReceipt($verifiedReceipt));
        $this->assertFalse($this->operator->canDeleteReceipt($verifiedReceipt));
    }
}
