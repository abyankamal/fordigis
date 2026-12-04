<?php

namespace Tests\Feature\Settlement;

use App\Models\MasterDokumenBundel;
use App\Models\PengajuanSpj;
use App\Models\PengajuanSpjDokumen;
use App\Models\UnitKerja;
use App\Models\User;
use Database\Seeders\UnitKerjaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BundleDocumentConfigTest extends TestCase
{
    use RefreshDatabase;

    private UnitKerja $kecamatan;

    private UnitKerja $kelurahanA;

    private UnitKerja $kelurahanB;

    private User $ppk;

    private User $bp;

    private User $bppA;

    private User $bppB;

    private User $lurahA;

    private User $pptk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(UnitKerjaSeeder::class);
        $this->kecamatan = UnitKerja::where('tipe', 'KECAMATAN')->orderBy('id')->firstOrFail();
        $kelurahans = UnitKerja::where('tipe', 'KELURAHAN')->orderBy('id')->take(2)->get();
        $this->kelurahanA = $kelurahans[0];
        $this->kelurahanB = $kelurahans[1];

        $this->ppk = User::factory()->create(['unit_kerja_id' => $this->kecamatan->id, 'role' => 'VERIFIKATOR']);
        $this->bp = User::factory()->create(['unit_kerja_id' => $this->kecamatan->id, 'role' => 'BP']);
        $this->bppA = User::factory()->create(['unit_kerja_id' => $this->kelurahanA->id, 'role' => 'BPP']);
        $this->bppB = User::factory()->create(['unit_kerja_id' => $this->kelurahanB->id, 'role' => 'BPP']);
        $this->lurahA = User::factory()->create(['unit_kerja_id' => $this->kelurahanA->id, 'role' => 'LURAH']);
        $this->pptk = User::factory()->create(['unit_kerja_id' => $this->kecamatan->id, 'role' => 'PPTK_KEC']);
    }

    public function test_only_verifikator_can_manage_bundle_document_configs(): void
    {
        $payload = [
            'jenis_bundel' => 'SPP_GU',
            'nama_dokumen' => 'Pakta Integritas',
            'is_required' => false,
        ];

        $this->actingAs($this->bp)->postJson('/api/v1/compliance/bundle-documents', $payload)->assertStatus(403);
        $this->actingAs($this->bppA)->postJson('/api/v1/compliance/bundle-documents', $payload)->assertStatus(403);
        $this->actingAs($this->pptk)->postJson('/api/v1/compliance/bundle-documents', $payload)->assertStatus(403);

        $createRes = $this->actingAs($this->ppk)
            ->postJson('/api/v1/compliance/bundle-documents', $payload)
            ->assertStatus(201);

        $docId = $createRes->json('data.id');
        $this->assertNotNull($docId);

        $this->actingAs($this->bp)
            ->putJson("/api/v1/compliance/bundle-documents/{$docId}", ['is_required' => true])
            ->assertStatus(403);

        $this->actingAs($this->ppk)
            ->putJson("/api/v1/compliance/bundle-documents/{$docId}", [
                'nama_dokumen' => 'Pakta Integritas Perubahan',
                'is_required' => true,
                'is_active' => false,
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.nama_dokumen', 'Pakta Integritas Perubahan')
            ->assertJsonPath('data.is_required', true)
            ->assertJsonPath('data.is_active', false);
    }

    public function test_draft_and_menunggu_ppk_reflect_live_config_while_approved_keeps_snapshot(): void
    {
        $draftBundle = PengajuanSpj::create([
            'nomor_bundel' => 'BND-LIVE-001',
            'unit_kerja_id' => $this->kecamatan->id,
            'user_id' => $this->bp->id,
            'jenis_bundel' => 'SPP_GU',
            'tahun_anggaran' => 2026,
            'bulan_periode' => 11,
            'status_bundel' => 'DRAFT',
        ]);

        $approvedBundle = PengajuanSpj::create([
            'nomor_bundel' => 'BND-SNAP-002',
            'unit_kerja_id' => $this->kecamatan->id,
            'user_id' => $this->bp->id,
            'jenis_bundel' => 'SPP_GU',
            'tahun_anggaran' => 2026,
            'bulan_periode' => 11,
            'status_bundel' => 'DISETUJUI_PPK',
            'ppk_skpd_id' => $this->ppk->id,
            'checklist_bagian_a' => [
                ['id' => 'A_01', 'name' => 'Snapshot NPD', 'required' => true, 'checked' => true],
            ],
        ]);

        // PPK ubah nama A_01 dan tambah dokumen baru untuk SPP_GU
        $a01 = MasterDokumenBundel::where('jenis_bundel', 'SPP_GU')->where('kode_dokumen', 'A_01')->firstOrFail();
        $this->actingAs($this->ppk)
            ->putJson("/api/v1/compliance/bundle-documents/{$a01->id}", [
                'nama_dokumen' => 'NPD Terbaru Live',
                'is_required' => false,
            ])
            ->assertStatus(200);

        $draftDetail = $this->actingAs($this->bp)->getJson("/api/v1/bundles/{$draftBundle->id}")->assertStatus(200);
        $draftChecklist = collect($draftDetail->json('data.checklist_bagian_a'));
        $this->assertSame('NPD Terbaru Live', $draftChecklist->firstWhere('id', 'A_01')['name']);
        $this->assertFalse($draftChecklist->firstWhere('id', 'A_01')['required']);

        $approvedDetail = $this->actingAs($this->bp)->getJson("/api/v1/bundles/{$approvedBundle->id}")->assertStatus(200);
        $approvedChecklist = collect($approvedDetail->json('data.checklist_bagian_a'));
        $this->assertCount(1, $approvedChecklist);
        $this->assertSame('Snapshot NPD', $approvedChecklist->first()['name']);

        // PPK tambah dokumen wajib baru, lalu approve-ppk pada bundel MENUNGGU_PPK tanpa payload harus tetap lulus & menyimpan snapshot baru
        $this->actingAs($this->ppk)
            ->postJson('/api/v1/compliance/bundle-documents', [
                'jenis_bundel' => 'SPP_GU',
                'kode_dokumen' => 'A_10',
                'nama_dokumen' => 'Pakta Integritas Baru',
                'is_required' => true,
            ])
            ->assertStatus(201);

        $draftBundle->update(['status_bundel' => 'MENUNGGU_PPK']);
        $requiredCodes = MasterDokumenBundel::active()
            ->where('jenis_bundel', 'SPP_GU')
            ->where('is_required', true)
            ->pluck('kode_dokumen')
            ->all();

        foreach ($requiredCodes as $code) {
            PengajuanSpjDokumen::create([
                'pengajuan_spj_id' => $draftBundle->id,
                'kode_dokumen' => $code,
                'nama_dokumen' => "Dokumen {$code}",
                'source_type' => 'LINK',
                'external_url' => "https://drive.google.com/file/d/{$code}/view",
                'file_path' => null,
                'file_name' => 'drive.google.com',
                'file_size' => 0,
                'mime_type' => 'text/uri-list',
                'uploaded_by' => $this->bp->id,
            ]);
        }

        $approveRes = $this->actingAs($this->ppk)
            ->postJson("/api/v1/bundles/{$draftBundle->id}/approve-ppk", [
                'checklist_bagian_a' => array_map(
                    fn (string $code): array => ['id' => $code, 'checked' => true],
                    $requiredCodes
                ),
            ])
            ->assertStatus(200);
        $snapChecklist = collect($approveRes->json('data.checklist_bagian_a'));
        $this->assertSame('Pakta Integritas Baru', $snapChecklist->firstWhere('id', 'A_10')['name']);
    }

    public function test_bundle_document_upload_preview_delete_and_idor_protection(): void
    {
        Storage::fake('local');

        $bundleKelA = PengajuanSpj::create([
            'nomor_bundel' => 'BND-KELA-001',
            'unit_kerja_id' => $this->kelurahanA->id,
            'user_id' => $this->bppA->id,
            'jenis_bundel' => 'LPJ_BPP',
            'tahun_anggaran' => 2026,
            'bulan_periode' => 11,
            'status_bundel' => 'DRAFT',
        ]);

        $file = UploadedFile::fake()->create('npd.pdf', 100, 'application/pdf');

        // Lurah (read-only) & BPP Kelurahan B (IDOR) ditolak
        $this->actingAs($this->lurahA)->postJson("/api/v1/bundles/{$bundleKelA->id}/documents", [
            'kode_dokumen' => 'A_01',
            'file' => $file,
        ])->assertStatus(403);

        $this->actingAs($this->bppB)->postJson("/api/v1/bundles/{$bundleKelA->id}/documents", [
            'kode_dokumen' => 'A_01',
            'file' => $file,
        ])->assertStatus(403);

        // BPP Kelurahan A berhasil upload saat DRAFT
        $this->actingAs($this->bppA)->postJson("/api/v1/bundles/{$bundleKelA->id}/documents", [
            'kode_dokumen' => 'A_01',
            'file' => $file,
        ])->assertStatus(200)->assertJsonPath('data.kode_dokumen', 'A_01');

        // Preview sukses untuk BPP A, ditolak untuk BPP B
        $this->actingAs($this->bppA)->get("/api/v1/bundles/{$bundleKelA->id}/documents/A_01/preview")->assertStatus(200);
        $this->actingAs($this->bppB)->get("/api/v1/bundles/{$bundleKelA->id}/documents/A_01/preview")->assertStatus(403);

        // Ubah status ke MENUNGGU_PPK -> upload/delete ditolak (422)
        $bundleKelA->update(['status_bundel' => 'MENUNGGU_PPK']);
        $this->actingAs($this->bppA)->deleteJson("/api/v1/bundles/{$bundleKelA->id}/documents/A_01")->assertStatus(422);

        // Kembalikan ke DRAFT -> delete berhasil
        $bundleKelA->update(['status_bundel' => 'DRAFT']);
        $this->actingAs($this->bppA)->deleteJson("/api/v1/bundles/{$bundleKelA->id}/documents/A_01")->assertStatus(200);
    }
}
