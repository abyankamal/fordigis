<?php

namespace Tests\Feature\Settlement;

use App\Contracts\BudgetReservationServiceInterface;
use App\Models\AnggaranKasBulanan;
use App\Models\AnggaranRekening;
use App\Models\Kuitansi;
use App\Models\MasterDokumenBundel;
use App\Models\PengajuanSpj;
use App\Models\PengajuanSpjDokumen;
use App\Models\UnitKerja;
use App\Models\User;
use App\Services\SettlementService;
use Database\Seeders\UnitKerjaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SettlementBundlingTest extends TestCase
{
    use RefreshDatabase;

    private User $bppUser;

    private UnitKerja $unit;

    private AnggaranRekening $rekening;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(UnitKerjaSeeder::class);
        $this->unit = UnitKerja::where('tipe', 'KECAMATAN')->orderBy('id')->firstOrFail();

        $this->bppUser = User::factory()->create([
            'unit_kerja_id' => $this->unit->id,
            'role' => 'BP',
        ]);

        $this->rekening = AnggaranRekening::create([
            'unit_kerja_id' => $this->unit->id,
            'kode_sub_kegiatan' => '7.01.01.2.01.0001',
            'nama_sub_kegiatan' => 'Koordinasi dan Penyusunan Rencana Operasional',
            'kode_rekening' => '5.1.02.01.01.0024',
            'nama_rekening' => 'Belanja Alat Tulis Kantor',
            'pagu_murni' => 50000000.00,
            'pagu_perubahan' => 50000000.00,
            'kategori_belanja' => 'B.1',
            'is_leaf' => true,
        ]);

        for ($m = 1; $m <= 12; $m++) {
            AnggaranKasBulanan::create([
                'anggaran_rekening_id' => $this->rekening->id,
                'bulan' => $m,
                'alokasi_pagu' => 10000000.00,
                'terkunci_bulan' => 0.00,
                'realisasi_bulan' => 0.00,
            ]);
        }
    }

    private function createKuitansiLolos(string $nomor, float $bruto, float $pajak = 0.0): Kuitansi
    {
        return Kuitansi::create([
            'nomor_kuitansi' => $nomor,
            'unit_kerja_id' => $this->unit->id,
            'anggaran_rekening_id' => $this->rekening->id,
            'user_id' => $this->bppUser->id,
            'bulan_anggaran' => 5,
            'tanggal_transaksi' => '2026-05-10',
            'uraian' => "Belanja untuk kuitansi {$nomor}",
            'nama_penerima' => 'CV Sukses Abadi',
            'nominal_bruto' => $bruto,
            'total_pajak' => $pajak,
            'nominal_neto' => $bruto - $pajak,
            'status' => 'LOLOS_VERIFIKASI',
        ]);
    }

    /**
     * Test pembuatan bundel SPJ menggabungkan kuitansi lolos verifikasi dan menghitung total secara akurat.
     */
    public function test_create_bundle_berhasil_menggabungkan_kuitansi_lolos_verifikasi_dan_menghitung_total(): void
    {
        $k1 = $this->createKuitansiLolos('KW-LOLOS-001', 4750000.00, 250000.00);
        $k2 = $this->createKuitansiLolos('KW-LOLOS-002', 2150000.00, 0.00);

        $payload = [
            'kuitansi_ids' => [$k1->id, $k2->id],
            'jenis_bundel' => 'SPP_GU',
            'tahun_anggaran' => 2026,
            'bulan_periode' => 5,
        ];

        $response = $this->actingAs($this->bppUser)
            ->postJson('/api/v1/bundles', $payload);

        $response->assertStatus(201)
            ->assertJson([
                'success' => true,
                'data' => [
                    'jenis_bundel' => 'SPP_GU',
                    'total_bruto' => 6900000,
                    'total_pajak' => 250000,
                    'total_neto' => 6650000,
                    'status_bundel' => 'DRAFT',
                ],
            ]);

        $this->assertEquals('DIBUNDEL', $k1->fresh()->status);
        $this->assertEquals('DIBUNDEL', $k2->fresh()->status);

        $this->assertDatabaseHas('pengajuan_spj_item', [
            'kuitansi_id' => $k1->id,
            'status_item' => 'AKTIF',
        ]);
    }

    /**
     * Test penolakan kuitansi yang belum lolos verifikasi saat dimasukkan ke dalam bundel.
     */
    public function test_menolak_kuitansi_yang_belum_lolos_verifikasi(): void
    {
        $kDraft = Kuitansi::create([
            'nomor_kuitansi' => 'KW-MASIH-DRAFT',
            'unit_kerja_id' => $this->unit->id,
            'anggaran_rekening_id' => $this->rekening->id,
            'user_id' => $this->bppUser->id,
            'bulan_anggaran' => 5,
            'tanggal_transaksi' => '2026-05-10',
            'uraian' => 'Kuitansi draft belum diverifikasi',
            'nama_penerima' => 'Toko ATK',
            'nominal_bruto' => 1000000.00,
            'total_pajak' => 0.00,
            'nominal_neto' => 1000000.00,
            'status' => 'MENUNGGU_VERIFIKASI',
        ]);

        $payload = [
            'kuitansi_ids' => [$kDraft->id],
            'jenis_bundel' => 'SPP_GU',
            'tahun_anggaran' => 2026,
        ];

        $response = $this->actingAs($this->bppUser)
            ->postJson('/api/v1/bundles', $payload);

        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
                'error' => [
                    'code' => 'BUNDLE_CREATION_FAILED',
                ],
            ]);
    }

    /**
     * Test proteksi anti-klaim ganda menolak kuitansi yang sudah aktif di bundel SPJ lain.
     */
    public function test_anti_double_claim_menolak_kuitansi_aktif_yang_sama_pada_dua_bundel(): void
    {
        $k1 = $this->createKuitansiLolos('KW-DOUBLE-001', 3000000.00);

        // Bundel 1 berhasil dibuat
        $res1 = $this->actingAs($this->bppUser)->postJson('/api/v1/bundles', [
            'kuitansi_ids' => [$k1->id],
            'jenis_bundel' => 'SPP_GU',
            'tahun_anggaran' => 2026,
        ]);
        $res1->assertStatus(201);

        // Bundel 2 mencoba memasukkan kuitansi yang sama -> DITOLAK
        $res2 = $this->actingAs($this->bppUser)->postJson('/api/v1/bundles', [
            'kuitansi_ids' => [$k1->id],
            'jenis_bundel' => 'SPP_GU',
            'tahun_anggaran' => 2026,
        ]);

        $res2->assertStatus(422)
            ->assertJson([
                'success' => false,
                'error' => [
                    'code' => 'BUNDLE_CREATION_FAILED',
                ],
            ]);
    }

    /**
     * Test fitur unbundle mengeluarkan kuitansi dan mengembalikan status ke LOLOS_VERIFIKASI.
     */
    public function test_unbundle_mengeluarkan_kuitansi_dan_mengembalikan_status_lolos_verifikasi(): void
    {
        $k1 = $this->createKuitansiLolos('KW-UNBUNDLE-001', 4000000.00);
        $k2 = $this->createKuitansiLolos('KW-UNBUNDLE-002', 2000000.00);

        $resCreate = $this->actingAs($this->bppUser)->postJson('/api/v1/bundles', [
            'kuitansi_ids' => [$k1->id, $k2->id],
            'jenis_bundel' => 'SPP_GU',
            'tahun_anggaran' => 2026,
        ]);
        $bundleId = $resCreate->json('data.id');

        // Unbundle k1
        $resUnbundle = $this->actingAs($this->bppUser)
            ->postJson("/api/v1/bundles/{$bundleId}/unbundle/{$k1->id}", [
                'reason' => 'Perlu pengecekan faktur ulang',
            ]);

        $resUnbundle->assertStatus(200);

        // Verifikasi status k1 kembali LOLOS_VERIFIKASI
        $this->assertEquals('LOLOS_VERIFIKASI', $k1->fresh()->status);

        // Verifikasi total bundel berkurang (hanya tinggal k2 = 2.000.000)
        $bundleRefreshed = PengajuanSpj::find($bundleId);
        $this->assertEquals(2000000.00, (float) $bundleRefreshed->total_bruto);

        // Sekarang k1 dapat dimasukkan ke bundel baru lain tanpa kendala
        $resNewBundle = $this->actingAs($this->bppUser)->postJson('/api/v1/bundles', [
            'kuitansi_ids' => [$k1->id],
            'jenis_bundel' => 'SPP_GU',
            'tahun_anggaran' => 2026,
        ]);
        $resNewBundle->assertStatus(201);
    }

    /**
     * Test pencatatan SP2D SIPD-RI mengeksekusi settleBudget() dan mengubah status menjadi SYNCED_SIPD.
     */
    public function test_record_sp2d_mengeksekusi_settle_budget_dan_sinkronisasi_sipd(): void
    {
        $budgetService = app(BudgetReservationServiceInterface::class);
        $nominal = 5000000.00;
        $bulan = 5;

        // 1. Kunci pagu anggaran
        $budgetService->reserveBudget((string) $this->rekening->id, $bulan, $nominal);

        // Verifikasi terkunci_bulan = 5.000.000, realisasi_bulan = 0
        $kas = AnggaranKasBulanan::where('anggaran_rekening_id', $this->rekening->id)
            ->where('bulan', $bulan)
            ->first();
        $this->assertEquals(5000000.00, (float) $kas->terkunci_bulan);
        $this->assertEquals(0.00, (float) $kas->realisasi_bulan);

        // 2. Buat kuitansi dan bundel
        $k = $this->createKuitansiLolos('KW-SIPD-001', $nominal);
        $resCreate = $this->actingAs($this->bppUser)->postJson('/api/v1/bundles', [
            'kuitansi_ids' => [$k->id],
            'jenis_bundel' => 'SPP_GU',
            'tahun_anggaran' => 2026,
        ]);
        $bundleId = $resCreate->json('data.id');

        // 3. SP2D wajib ditolak (422) jika bundel masih DRAFT atau MENUNGGU_PPK
        $this->actingAs($this->bppUser)->postJson("/api/v1/bundles/{$bundleId}/sp2d", [
            'nomor_sp2d' => '0451/SP2D-GU/4.01.01/2026',
        ])->assertStatus(422);

        $this->actingAs($this->bppUser)->postJson("/api/v1/bundles/{$bundleId}/submit-ppk")
            ->assertStatus(200)
            ->assertJsonPath('data.status_bundel', 'MENUNGGU_PPK');

        $this->actingAs($this->bppUser)->postJson("/api/v1/bundles/{$bundleId}/sp2d", [
            'nomor_sp2d' => '0451/SP2D-GU/4.01.01/2026',
        ])->assertStatus(422);

        // BPP dan LURAH ditolak (403) saat mencoba approve-ppk
        $lurahUser = User::factory()->create(['unit_kerja_id' => $this->unit->id, 'role' => 'LURAH']);
        $this->actingAs($this->bppUser)->postJson("/api/v1/bundles/{$bundleId}/approve-ppk")->assertStatus(403);
        $this->actingAs($lurahUser)->postJson("/api/v1/bundles/{$bundleId}/approve-ppk")->assertStatus(403);

        // VERIFIKATOR (PPK) menyetujui 9 dokumen Bagian A
        $verifikatorUser = User::factory()->create(['unit_kerja_id' => $this->unit->id, 'role' => 'VERIFIKATOR']);
        $checklistPayload = $this->seedRequiredBundleDocsAndChecklist($bundleId);
        $this->actingAs($verifikatorUser)->postJson("/api/v1/bundles/{$bundleId}/approve-ppk", $checklistPayload)
            ->assertStatus(200)
            ->assertJsonPath('data.status_bundel', 'DISETUJUI_PPK');

        // 4. Catat SP2D SIPD-RI setelah DISETUJUI_PPK
        $resSp2d = $this->actingAs($this->bppUser)->postJson("/api/v1/bundles/{$bundleId}/sp2d", [
            'nomor_sp2d' => '0451/SP2D-GU/4.01.01/2026',
            'nomor_spp' => '001/SPP-GU/4.01.01/2026',
            'tanggal_sp2d' => '2026-06-15',
        ]);

        $resSp2d->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [
                    'status_bundel' => 'SYNCED_SIPD',
                    'nomor_sp2d_sipd' => '0451/SP2D-GU/4.01.01/2026',
                ],
            ]);

        // Verifikasi status kuitansi menjadi SELESAI_SP2D
        $this->assertEquals('SELESAI_SP2D', $k->fresh()->status);

        // Verifikasi kuncian pagu berpindah ke realisasi definitif di tabel anggaran_kas_bulanan
        $kasRefreshed = AnggaranKasBulanan::where('anggaran_rekening_id', $this->rekening->id)
            ->where('bulan', $bulan)
            ->first();
        $this->assertEquals(0.00, (float) $kasRefreshed->terkunci_bulan);
        $this->assertEquals(5000000.00, (float) $kasRefreshed->realisasi_bulan);
    }

    /**
     * Test unbundle ditolak (422) pada bundel non-DRAFT dan mengembalikan 404 bila bundel tidak ada.
     */
    public function test_unbundle_ditolak_jika_status_bukan_draft_dan_404_jika_bundel_tidak_ada(): void
    {
        $k = $this->createKuitansiLolos('KW-UNBUNDLE-GUARD', 2500000.00);

        $resCreate = $this->actingAs($this->bppUser)->postJson('/api/v1/bundles', [
            'kuitansi_ids' => [$k->id],
            'jenis_bundel' => 'SPP_GU',
            'tahun_anggaran' => 2026,
        ]);
        $resCreate->assertStatus(201);
        $bundleId = $resCreate->json('data.id');

        // Ajukan ke PPK -> status menjadi MENUNGGU_PPK
        $this->actingAs($this->bppUser)->postJson("/api/v1/bundles/{$bundleId}/submit-ppk")
            ->assertStatus(200);

        $this->actingAs($this->bppUser)
            ->postJson("/api/v1/bundles/{$bundleId}/unbundle/{$k->id}")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'UNBUNDLE_FAILED');

        $this->assertEquals('DIBUNDEL', $k->fresh()->status);

        // Bundel tidak ditemukan -> 404
        $this->actingAs($this->bppUser)
            ->postJson("/api/v1/bundles/999999/unbundle/{$k->id}")
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'BUNDLE_NOT_FOUND');

        // Unit kerja tidak valid pada store -> 422
        $k2 = $this->createKuitansiLolos('KW-UNIT-INVALID', 1000000.00);
        $this->actingAs($this->bppUser)->postJson('/api/v1/bundles', [
            'kuitansi_ids' => [$k2->id],
            'jenis_bundel' => 'SPP_GU',
            'tahun_anggaran' => 2026,
            'unit_kerja_id' => 999999,
        ])->assertStatus(422);
    }

    /**
     * Test retry pada bundel SYNCED_SIPD dengan nomor SP2D sama mengembalikan 422 INVALID_BUNDLE_STATE,
     * dan duplikasi nomor SP2D pada bundel berbeda (termasuk beda huruf besar/kecil & spasi) ditolak 422.
     */
    public function test_record_sp2d_menolak_duplikasi_case_insensitive_dan_menjaga_state_synced_sipd(): void
    {
        $budgetService = app(BudgetReservationServiceInterface::class);
        $verifikator = User::factory()->create(['unit_kerja_id' => $this->unit->id, 'role' => 'VERIFIKATOR']);

        // Bundel 1
        $budgetService->reserveBudget((string) $this->rekening->id, 5, 1000000.00);
        $k1 = $this->createKuitansiLolos('KW-DUP-SP2D-1', 1000000.00);
        $b1Id = $this->actingAs($this->bppUser)->postJson('/api/v1/bundles', [
            'kuitansi_ids' => [$k1->id],
            'jenis_bundel' => 'SPP_GU',
            'tahun_anggaran' => 2026,
        ])->json('data.id');
        $this->actingAs($this->bppUser)->postJson("/api/v1/bundles/{$b1Id}/submit-ppk")->assertStatus(200);
        $this->actingAs($verifikator)->postJson("/api/v1/bundles/{$b1Id}/approve-ppk", $this->seedRequiredBundleDocsAndChecklist($b1Id))->assertStatus(200);
        $this->actingAs($this->bppUser)->postJson("/api/v1/bundles/{$b1Id}/sp2d", [
            'nomor_sp2d' => '0451/SP2D-GU/UNIK/2026',
        ])->assertStatus(200);

        // Retry pada bundel yang sudah SYNCED_SIPD dengan nomor yang sama -> INVALID_BUNDLE_STATE
        $this->actingAs($this->bppUser)->postJson("/api/v1/bundles/{$b1Id}/sp2d", [
            'nomor_sp2d' => '0451/SP2D-GU/UNIK/2026',
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_BUNDLE_STATE');

        // Bundel 2 mencoba memakai nomor SP2D sama dengan variasi huruf kecil & spasi -> ditolak 422
        $budgetService->reserveBudget((string) $this->rekening->id, 5, 1000000.00);
        $k2 = $this->createKuitansiLolos('KW-DUP-SP2D-2', 1000000.00);
        $b2Id = $this->actingAs($this->bppUser)->postJson('/api/v1/bundles', [
            'kuitansi_ids' => [$k2->id],
            'jenis_bundel' => 'SPP_GU',
            'tahun_anggaran' => 2026,
        ])->json('data.id');
        $this->actingAs($this->bppUser)->postJson("/api/v1/bundles/{$b2Id}/submit-ppk")->assertStatus(200);
        $this->actingAs($verifikator)->postJson("/api/v1/bundles/{$b2Id}/approve-ppk", $this->seedRequiredBundleDocsAndChecklist($b2Id))->assertStatus(200);
        $this->actingAs($this->bppUser)->postJson("/api/v1/bundles/{$b2Id}/sp2d", [
            'nomor_sp2d' => '  0451/sp2d-gu/unik/2026  ',
        ])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_BUNDLE_STATE');
    }

    /**
     * Test recordSipdSp2d menolak role Kecamatan non-BP dan mengembalikan 422 PAGU_OVERLIMIT bila RAK hilang.
     */
    public function test_record_sp2d_menolak_non_bp_kecamatan_dan_rak_hilang(): void
    {
        $verifikator = User::factory()->create(['unit_kerja_id' => $this->unit->id, 'role' => 'VERIFIKATOR']);
        $settlementService = app(SettlementService::class);

        $k = $this->createKuitansiLolos('KW-NON-BP-SP2D', 1000000.00);
        $bId = $this->actingAs($this->bppUser)->postJson('/api/v1/bundles', [
            'kuitansi_ids' => [$k->id],
            'jenis_bundel' => 'SPP_GU',
            'tahun_anggaran' => 2026,
        ])->json('data.id');
        $this->actingAs($this->bppUser)->postJson("/api/v1/bundles/{$bId}/submit-ppk")->assertStatus(200);
        $this->actingAs($verifikator)->postJson("/api/v1/bundles/{$bId}/approve-ppk", $this->seedRequiredBundleDocsAndChecklist($bId))->assertStatus(200);

        // Non-BP Kecamatan (VERIFIKATOR) ditolak 403 di API & InvalidArgumentException di service
        $this->actingAs($verifikator)->postJson("/api/v1/bundles/{$bId}/sp2d", [
            'nomor_sp2d' => '0452/SP2D-GU/NONBP/2026',
        ])->assertStatus(403);

        try {
            $settlementService->recordSipdSp2d($bId, '0452/SP2D-GU/NONBP/2026', null, null, $verifikator);
            $this->fail('Expected InvalidArgumentException for non-BP actor.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Hanya BP Kecamatan', $e->getMessage());
        }

        // Hapus baris RAK bulan 5 agar memicu PaguOverlimitException -> HTTP 422 PAGU_OVERLIMIT (bukan 404/500)
        AnggaranKasBulanan::where('anggaran_rekening_id', $this->rekening->id)->where('bulan', 5)->delete();
        $this->actingAs($this->bppUser)->postJson("/api/v1/bundles/{$bId}/sp2d", [
            'nomor_sp2d' => '0452/SP2D-GU/RAK-HILANG/2026',
        ])->assertStatus(422)->assertJsonPath('error.code', 'PAGU_OVERLIMIT');
    }

    /**
     * Test bundel multi-rekening dengan bulan 2-digit (2 dan 10) membukukan realisasi dengan akurat.
     */
    public function test_record_sp2d_multi_rekening_dan_bulan_dua_digit(): void
    {
        $budgetService = app(BudgetReservationServiceInterface::class);
        $verifikator = User::factory()->create(['unit_kerja_id' => $this->unit->id, 'role' => 'VERIFIKATOR']);

        $budgetService->reserveBudget((string) $this->rekening->id, 2, 1000000.00);
        $budgetService->reserveBudget((string) $this->rekening->id, 10, 2000000.00);

        $kBulan2 = $this->createKuitansiLolos('KW-BLN-02', 1000000.00);
        $kBulan2->update(['bulan_anggaran' => 2]);

        $kBulan10 = $this->createKuitansiLolos('KW-BLN-10', 2000000.00);
        $kBulan10->update(['bulan_anggaran' => 10]);

        $bId = $this->actingAs($this->bppUser)->postJson('/api/v1/bundles', [
            'kuitansi_ids' => [$kBulan10->id, $kBulan2->id],
            'jenis_bundel' => 'SPP_GU',
            'tahun_anggaran' => 2026,
        ])->json('data.id');
        $this->actingAs($this->bppUser)->postJson("/api/v1/bundles/{$bId}/submit-ppk")->assertStatus(200);
        $this->actingAs($verifikator)->postJson("/api/v1/bundles/{$bId}/approve-ppk", $this->seedRequiredBundleDocsAndChecklist($bId))->assertStatus(200);

        $this->actingAs($this->bppUser)->postJson("/api/v1/bundles/{$bId}/sp2d", [
            'nomor_sp2d' => '0453/SP2D-GU/MULTI/2026',
        ])->assertStatus(200)->assertJsonPath('data.status_bundel', 'SYNCED_SIPD');

        $kas2 = AnggaranKasBulanan::where('anggaran_rekening_id', $this->rekening->id)->where('bulan', 2)->first();
        $kas10 = AnggaranKasBulanan::where('anggaran_rekening_id', $this->rekening->id)->where('bulan', 10)->first();

        $this->assertEquals(0.00, (float) $kas2->terkunci_bulan);
        $this->assertEquals(1000000.00, (float) $kas2->realisasi_bulan);
        $this->assertEquals(0.00, (float) $kas10->terkunci_bulan);
        $this->assertEquals(2000000.00, (float) $kas10->realisasi_bulan);
    }

    public function test_bundle_document_supports_https_external_link_and_safely_handles_preview_and_replacement(): void
    {
        Storage::fake('local');

        $k = $this->createKuitansiLolos('KW-LINK-01', 1500000.00);
        $bundleId = $this->actingAs($this->bppUser)->postJson('/api/v1/bundles', [
            'kuitansi_ids' => [$k->id],
            'jenis_bundel' => 'SPP_GU',
            'tahun_anggaran' => 2026,
        ])->assertStatus(201)->json('data.id');

        // 1. Tolak URL non-HTTPS dan pengiriman file + external_url bersamaan
        $this->actingAs($this->bppUser)->postJson("/api/v1/bundles/{$bundleId}/documents", [
            'kode_dokumen' => 'A_01',
            'external_url' => 'http://drive.google.com/file/d/abc/view',
        ])->assertStatus(422)->assertJsonValidationErrors(['external_url']);

        $this->actingAs($this->bppUser)->postJson("/api/v1/bundles/{$bundleId}/documents", [
            'kode_dokumen' => 'A_01',
            'external_url' => 'javascript:alert(1)',
        ])->assertStatus(422)->assertJsonValidationErrors(['external_url']);

        $this->actingAs($this->bppUser)->post("/api/v1/bundles/{$bundleId}/documents", [
            'kode_dokumen' => 'A_01',
            'file' => UploadedFile::fake()->create('npd.pdf', 100, 'application/pdf'),
            'external_url' => 'https://drive.google.com/file/d/abc/view',
        ], ['Accept' => 'application/json'])->assertStatus(422);

        // 2. Unggah file fisik terlebih dahulu, lalu ganti dengan link eksternal -> file lama terhapus
        $uploadRes = $this->actingAs($this->bppUser)->post("/api/v1/bundles/{$bundleId}/documents", [
            'kode_dokumen' => 'A_01',
            'file' => UploadedFile::fake()->create('npd-lama.pdf', 100, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertOk();
        $this->assertEquals('FILE', $uploadRes->json('data.source_type'));
        $storedFiles = Storage::disk('local')->allFiles("bundles/2026/{$bundleId}");
        $this->assertCount(1, $storedFiles);

        $linkUrl = 'https://drive.google.com/file/d/1AbCDefGhI/view?usp=sharing';
        $linkRes = $this->actingAs($this->bppUser)->postJson("/api/v1/bundles/{$bundleId}/documents", [
            'kode_dokumen' => 'A_01',
            'external_url' => $linkUrl,
        ])->assertOk();

        $linkRes->assertJsonPath('data.source_type', 'LINK')
            ->assertJsonPath('data.external_url', $linkUrl)
            ->assertJsonPath('data.preview_url', null);

        Storage::disk('local')->assertMissing($storedFiles[0]);

        // 3. Detail bundel mengembalikan metadata LINK dan preview endpoint mengembalikan 404 (bukan TypeError 500)
        $detailRes = $this->actingAs($this->bppUser)->getJson("/api/v1/bundles/{$bundleId}")->assertOk();
        $docA01 = collect($detailRes->json('data.checklist_bagian_a'))->firstWhere('id', 'A_01');
        $this->assertEquals('LINK', $docA01['uploaded_file']['source_type']);
        $this->assertEquals($linkUrl, $docA01['uploaded_file']['external_url']);
        $this->assertNull($docA01['uploaded_file']['preview_url']);

        $this->actingAs($this->bppUser)
            ->get("/api/v1/bundles/{$bundleId}/documents/A_01/preview")
            ->assertStatus(404);
    }

    public function test_approve_ppk_rejects_empty_checklist_or_missing_required_documents(): void
    {
        $verifikator = User::factory()->create(['unit_kerja_id' => $this->unit->id, 'role' => 'VERIFIKATOR']);
        $k = $this->createKuitansiLolos('KW-PPK-GUARD-001', 1500000.00);
        $bundleId = $this->actingAs($this->bppUser)->postJson('/api/v1/bundles', [
            'kuitansi_ids' => [$k->id],
            'jenis_bundel' => 'SPP_GU',
            'tahun_anggaran' => 2026,
        ])->json('data.id');

        $this->actingAs($this->bppUser)->postJson("/api/v1/bundles/{$bundleId}/submit-ppk")->assertOk();

        // Payload kosong ditolak 422
        $this->actingAs($verifikator)->postJson("/api/v1/bundles/{$bundleId}/approve-ppk", [])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'APPROVE_PPK_FAILED');

        // Checklist dicentang semua, tetapi dokumen wajib belum diunggah -> ditolak 422
        $configs = MasterDokumenBundel::active()->where('jenis_bundel', 'SPP_GU')->get();
        $ids = $configs->isNotEmpty()
            ? $configs->pluck('kode_dokumen')->all()
            : ['A_01', 'A_02', 'A_03', 'A_04', 'A_05', 'A_06', 'A_07', 'A_08', 'A_09'];

        $this->actingAs($verifikator)->postJson("/api/v1/bundles/{$bundleId}/approve-ppk", [
            'checklist_bagian_a' => array_map(fn (string $code) => ['id' => $code, 'checked' => true], $ids),
        ])->assertStatus(422)->assertJsonPath('error.code', 'APPROVE_PPK_FAILED');
    }

    public function test_reject_ppk_returns_bundle_to_draft_and_blocks_non_verifier(): void
    {
        $verifikator = User::factory()->create(['unit_kerja_id' => $this->unit->id, 'role' => 'VERIFIKATOR']);
        $k = $this->createKuitansiLolos('KW-PPK-REJECT-001', 1500000.00);
        $bundleId = $this->actingAs($this->bppUser)->postJson('/api/v1/bundles', [
            'kuitansi_ids' => [$k->id],
            'jenis_bundel' => 'SPP_GU',
            'tahun_anggaran' => 2026,
        ])->json('data.id');

        $this->actingAs($this->bppUser)->postJson("/api/v1/bundles/{$bundleId}/submit-ppk")->assertOk();

        // BP tidak berwenang reject-ppk -> 403
        $this->actingAs($this->bppUser)->postJson("/api/v1/bundles/{$bundleId}/reject-ppk", [
            'alasan' => 'Coba-coba',
        ])->assertStatus(403);

        // VERIFIKATOR mengembalikan bundel ke DRAFT -> berhasil & bisa unbundle lagi
        $this->actingAs($verifikator)->postJson("/api/v1/bundles/{$bundleId}/reject-ppk", [
            'alasan' => 'NPD belum ditandatangani.',
        ])->assertOk()->assertJsonPath('data.status_bundel', 'DRAFT');

        $this->actingAs($this->bppUser)->postJson("/api/v1/bundles/{$bundleId}/unbundle/{$k->id}")
            ->assertOk();
    }

    /**
     * @return array{checklist_bagian_a: array<int, array{id: string, checked: bool}>}
     */
    private function seedRequiredBundleDocsAndChecklist(int $bundleId): array
    {
        $configs = MasterDokumenBundel::active()
            ->where('jenis_bundel', 'SPP_GU')
            ->get();

        $codes = $configs->isNotEmpty()
            ? $configs->where('is_required', true)->pluck('kode_dokumen')->all()
            : ['A_01', 'A_02', 'A_03', 'A_04', 'A_05', 'A_06', 'A_07', 'A_08', 'A_09'];

        foreach ($codes as $code) {
            PengajuanSpjDokumen::updateOrCreate(
                ['pengajuan_spj_id' => $bundleId, 'kode_dokumen' => $code],
                [
                    'nama_dokumen' => "Dokumen {$code}",
                    'source_type' => 'LINK',
                    'external_url' => "https://drive.google.com/file/d/{$code}/view",
                    'file_path' => null,
                    'file_name' => 'drive.google.com',
                    'file_size' => 0,
                    'mime_type' => 'text/uri-list',
                    'uploaded_by' => $this->bppUser->id,
                ]
            );
        }

        return [
            'checklist_bagian_a' => array_map(
                fn (string $code): array => ['id' => $code, 'checked' => true],
                $codes
            ),
        ];
    }

    public function test_duplicate_manual_nomor_bundel_returns_422_and_status_bundel_is_always_draft(): void
    {
        $k1 = $this->createKuitansiLolos('KW-MAN-BND-1', 500000.00);
        $k2 = $this->createKuitansiLolos('KW-MAN-BND-2', 500000.00);

        $first = $this->actingAs($this->bppUser)->postJson('/api/v1/bundles', [
            'kuitansi_ids' => [$k1->id],
            'jenis_bundel' => 'SPP_GU',
            'tahun_anggaran' => 2026,
            'nomor_bundel' => 'SPP-GU/MANUAL/2026/001',
        ])->assertCreated();

        $this->assertSame('DRAFT', $first->json('data.status_bundel'));

        // Duplikat manual nomor_bundel -> 422 (bukan 500)
        $this->actingAs($this->bppUser)->postJson('/api/v1/bundles', [
            'kuitansi_ids' => [$k2->id],
            'jenis_bundel' => 'SPP_GU',
            'tahun_anggaran' => 2026,
            'nomor_bundel' => 'SPP-GU/MANUAL/2026/001',
        ])->assertStatus(422);

        // Service-level status_bundel override diabaikan (tetap DRAFT)
        $createdByService = app(SettlementService::class)->createBundle([
            'jenis_bundel' => 'SPP_GU',
            'tahun_anggaran' => 2026,
            'nomor_bundel' => 'SPP-GU/MANUAL/2026/002',
            'status_bundel' => 'DISETUJUI_PPK',
        ], [$k2->id], $this->bppUser);

        $this->assertSame('DRAFT', $createdByService->status_bundel);
    }

    public function test_bundle_rejects_receipt_from_different_fiscal_year(): void
    {
        $k2026 = $this->createKuitansiLolos('KW-TA2026-BND', 1000000.00);

        $this->actingAs($this->bppUser)
            ->postJson('/api/v1/bundles', [
                'kuitansi_ids' => [$k2026->id],
                'jenis_bundel' => 'SPP_GU',
                'tahun_anggaran' => 2027,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'BUNDLE_CREATION_FAILED');
    }
}
