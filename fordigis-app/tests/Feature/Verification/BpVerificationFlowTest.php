<?php

namespace Tests\Feature\Verification;

use App\Models\AnggaranKasBulanan;
use App\Models\AnggaranRekening;
use App\Models\Kuitansi;
use App\Models\KuitansiLampiran;
use App\Models\MasterChecklistItem;
use App\Models\UnitKerja;
use App\Models\User;
use App\Services\ReceiptWorkflowService;
use App\Services\VerificationService;
use Database\Seeders\MasterChecklistSeeder;
use Database\Seeders\UnitKerjaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class BpVerificationFlowTest extends TestCase
{
    use RefreshDatabase;

    private UnitKerja $kecamatan;

    private UnitKerja $kelurahan;

    private AnggaranRekening $rekKecamatan;

    private AnggaranRekening $rekKelurahan;

    private User $bp;

    private User $bpp;

    private User $verifikator;

    private User $sekmat;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(UnitKerjaSeeder::class);
        $this->seed(MasterChecklistSeeder::class);

        $this->kecamatan = UnitKerja::where('tipe', 'KECAMATAN')->firstOrFail();
        $this->kelurahan = UnitKerja::where('tipe', 'KELURAHAN')->firstOrFail();

        $this->rekKecamatan = $this->createRekeningWithKas($this->kecamatan->id, '5.1.02.01.01.0201');
        $this->rekKelurahan = $this->createRekeningWithKas($this->kelurahan->id, '5.1.02.01.01.0202');

        $this->bp = User::factory()->create(['role' => 'BP', 'unit_kerja_id' => $this->kecamatan->id]);
        $this->bpp = User::factory()->create(['role' => 'BPP', 'unit_kerja_id' => $this->kelurahan->id]);
        $this->verifikator = User::factory()->create(['role' => 'VERIFIKATOR', 'unit_kerja_id' => $this->kecamatan->id]);
        $this->sekmat = User::factory()->create(['role' => 'SEKMAT', 'unit_kerja_id' => $this->kecamatan->id]);
    }

    private function createRekeningWithKas(int $unitId, string $kodeRek): AnggaranRekening
    {
        $rek = AnggaranRekening::create([
            'unit_kerja_id' => $unitId,
            'kode_sub_kegiatan' => '7.01.01.2.01.0001',
            'nama_sub_kegiatan' => 'Kegiatan Test BP Verification',
            'kode_rekening' => $kodeRek,
            'nama_rekening' => 'Belanja ATK Test',
            'pagu_murni' => 12000000,
            'pagu_perubahan' => 12000000,
            'kategori_belanja' => 'B.1',
            'is_leaf' => true,
        ]);

        for ($m = 1; $m <= 12; $m++) {
            AnggaranKasBulanan::create([
                'anggaran_rekening_id' => $rek->id,
                'bulan' => $m,
                'alokasi_pagu' => 1000000,
                'terkunci_bulan' => 0,
                'realisasi_bulan' => 0,
            ]);
        }

        return $rek;
    }

    private function createDraftWithAttachment(
        User $creator,
        AnggaranRekening $rek,
        string $nomor,
        float $bruto = 200000,
        float $pajak = 0
    ): Kuitansi {
        $k = Kuitansi::create([
            'nomor_kuitansi' => $nomor,
            'unit_kerja_id' => $rek->unit_kerja_id,
            'anggaran_rekening_id' => $rek->id,
            'user_id' => $creator->id,
            'bulan_anggaran' => 2,
            'tanggal_transaksi' => '2026-02-10',
            'uraian' => 'Belanja Test',
            'nama_penerima' => 'Toko Test',
            'nominal_bruto' => $bruto,
            'total_pajak' => $pajak,
            'nominal_neto' => $bruto - $pajak,
            'status' => 'DRAFT',
        ]);

        KuitansiLampiran::create([
            'kuitansi_id' => $k->id,
            'anggaran_rekening_id' => $rek->id,
            'nama_dokumen' => 'Nota Test',
            'file_name' => 'nota.pdf',
            'file_path' => 'lampiran/nota.pdf',
            'file_size' => 1024,
            'mime_type' => 'application/pdf',
            'file_hash' => hash('sha256', $nomor),
        ]);

        return $k;
    }

    private function requiredChecklistPayload(): array
    {
        return MasterChecklistItem::where('kategori_belanja', 'B.1')
            ->where('is_active', true)
            ->where('is_required', true)
            ->get()
            ->map(fn ($item) => ['item_id' => $item->id, 'status' => 'SESUAI'])
            ->values()
            ->all();
    }

    public function test_bp_cannot_auto_finalize_and_submit_goes_to_menunggu_verifikasi(): void
    {
        $this->assertFalse($this->bp->canAutoFinalizeReceipt());
        $this->assertTrue($this->bp->canVerifyReceipt());

        $draft = $this->createDraftWithAttachment($this->bp, $this->rekKecamatan, 'KW-BP-GATE-01');

        $this->actingAs($this->bp)
            ->postJson("/api/v1/receipts/{$draft->id}/submit")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'MENUNGGU_VERIFIKASI');

        $draft->refresh();
        $this->assertEquals('MENUNGGU_VERIFIKASI', $draft->status);
        $this->assertNull($draft->qr_token);
        $this->assertNull($draft->verifikator_id);
        $this->assertDatabaseHas('kuitansi_riwayat', [
            'kuitansi_id' => $draft->id,
            'action' => 'SUBMITTED_TO_VERIFICATION',
            'status_baru' => 'MENUNGGU_VERIFIKASI',
        ]);

        $kas = AnggaranKasBulanan::where('anggaran_rekening_id', $this->rekKecamatan->id)
            ->where('bulan', 2)
            ->firstOrFail();
        $this->assertEquals(200000, (float) $kas->terkunci_bulan);

        $revisiMayor = $this->createDraftWithAttachment($this->bp, $this->rekKecamatan, 'KW-BP-GATE-02');
        $revisiMayor->update(['status' => 'REVISI_MAYOR']);

        $this->actingAs($this->bp)
            ->postJson("/api/v1/receipts/{$revisiMayor->id}/submit")
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'MENUNGGU_VERIFIKASI');

        $revisiMayor->refresh();
        $this->assertNull($revisiMayor->qr_token);
        $this->assertNull($revisiMayor->verifikator_id);
    }

    public function test_self_approval_guard_blocks_bp_verifikator_and_sekmat(): void
    {
        $verificationService = app(VerificationService::class);
        $checklist = $this->requiredChecklistPayload();

        foreach ([$this->bp, $this->verifikator, $this->sekmat] as $index => $actor) {
            $kuitansi = $this->createDraftWithAttachment(
                $actor,
                $this->rekKecamatan,
                "KW-SELF-{$index}"
            );
            $kuitansi->update(['status' => 'MENUNGGU_VERIFIKASI']);

            try {
                $verificationService->processAction(
                    (string) $kuitansi->id,
                    'LOLOS_VERIFIKASI',
                    ['notes' => 'Self approve', 'checklist_results' => $checklist],
                    (string) $actor->id
                );
                $this->fail("Expected self-approval guard to block {$actor->role}.");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('memverifikasi kuitansinya sendiri', $e->getMessage());
            }
        }
    }

    public function test_verifikator_can_approve_bp_receipt_and_bp_can_still_verify_bpp_receipt(): void
    {
        $checklist = $this->requiredChecklistPayload();

        $bpReceipt = $this->createDraftWithAttachment($this->bp, $this->rekKecamatan, 'KW-BP-APP-01');
        $this->actingAs($this->bp)
            ->postJson("/api/v1/receipts/{$bpReceipt->id}/submit")
            ->assertStatus(200);

        $this->actingAs($this->verifikator)
            ->postJson("/api/v1/verification/{$bpReceipt->id}/action", [
                'action' => 'VERIFIED',
                'notes' => 'Disetujui Verifikator',
                'checklist_results' => $checklist,
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.new_status', 'LOLOS_VERIFIKASI');

        $bpReceipt->refresh();
        $this->assertNotNull($bpReceipt->qr_token);
        $this->assertEquals($this->verifikator->id, $bpReceipt->verifikator_id);

        $bppReceipt = $this->createDraftWithAttachment($this->bpp, $this->rekKelurahan, 'KW-BPP-APP-01');
        $bppReceipt->update(['status' => 'MENUNGGU_VERIFIKASI']);

        $this->actingAs($this->bp)
            ->getJson("/api/v1/receipts/{$bppReceipt->id}")
            ->assertOk()
            ->assertJsonPath('data.unit_kerja.tipe', 'KELURAHAN');

        $this->actingAs($this->bp)
            ->postJson("/api/v1/verification/{$bppReceipt->id}/action", [
                'action' => 'VERIFIED',
                'notes' => 'Diverifikasi BP',
                'checklist_results' => $checklist,
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.new_status', 'LOLOS_VERIFIKASI');
    }

    public function test_bp_cannot_see_open_or_verify_kecamatan_receipt(): void
    {
        $pptkKec = User::factory()->create([
            'unit_kerja_id' => $this->kecamatan->id,
            'role' => 'PPTK_KEC',
        ]);
        $kecReceipt = $this->createDraftWithAttachment($pptkKec, $this->rekKecamatan, 'KW-KEC-ONLY-01');
        $kecReceipt->update(['status' => 'MENUNGGU_VERIFIKASI']);

        // 1. Tidak muncul di antrean verifikasi BP
        $queueRes = $this->actingAs($this->bp)->getJson('/api/v1/verification/queue')->assertOk();
        $ids = collect($queueRes->json('data'))->pluck('kuitansi_id')->all();
        $this->assertNotContains($kecReceipt->id, $ids);

        // 2. Ditolak 403 saat membuka workspace verifikasi & detail API
        $this->actingAs($this->bp)->get("/verification/{$kecReceipt->id}/workspace")->assertStatus(403);
        $this->actingAs($this->bp)
            ->getJson("/api/v1/verification/{$kecReceipt->id}")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');

        // 3. Ditolak 403 saat mencoba memproses verifikasi
        $this->actingAs($this->bp)
            ->postJson("/api/v1/verification/{$kecReceipt->id}/action", [
                'action' => 'VERIFIED',
                'notes' => 'Tidak boleh',
                'checklist_results' => $this->requiredChecklistPayload(),
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');
    }

    public function test_auto_check_rejects_invalid_nominal_or_tax_before_reserving_budget(): void
    {
        $workflowService = app(ReceiptWorkflowService::class);

        $zeroBruto = $this->createDraftWithAttachment($this->bp, $this->rekKecamatan, 'KW-CHK-01', 0, 0);
        $negativeTax = $this->createDraftWithAttachment($this->bp, $this->rekKecamatan, 'KW-CHK-02', 100000, -5000);
        $excessTax = $this->createDraftWithAttachment($this->bp, $this->rekKecamatan, 'KW-CHK-03', 100000, 150000);

        foreach ([$zeroBruto, $negativeTax, $excessTax] as $invalidReceipt) {
            try {
                $workflowService->submitToPptk($invalidReceipt->id, $this->bp);
                $this->fail("Expected auto-check failure for {$invalidReceipt->nomor_kuitansi}.");
            } catch (InvalidArgumentException) {
                $kas = AnggaranKasBulanan::where('anggaran_rekening_id', $this->rekKecamatan->id)
                    ->where('bulan', 2)
                    ->firstOrFail();
                $this->assertEquals(0, (float) $kas->terkunci_bulan);
            }
        }
    }
}
