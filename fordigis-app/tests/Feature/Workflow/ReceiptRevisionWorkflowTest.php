<?php

namespace Tests\Feature\Workflow;

use App\Models\AnggaranKasBulanan;
use App\Models\AnggaranRekening;
use App\Models\Kuitansi;
use App\Models\KuitansiLampiran;
use App\Models\KuitansiVerifikasiChecklist;
use App\Models\MasterChecklistItem;
use App\Models\UnitKerja;
use App\Models\User;
use Database\Seeders\MasterChecklistSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReceiptRevisionWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private UnitKerja $unit;

    private AnggaranRekening $rekening;

    private AnggaranKasBulanan $kasBulanan;

    private User $operator;

    private User $otherOperator;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->unit = UnitKerja::create([
            'kode_unit' => '7.01.01',
            'nama_unit' => 'Kelurahan Sukagalih',
            'tipe' => 'KELURAHAN',
            'is_active' => true,
        ]);

        $this->rekening = AnggaranRekening::create([
            'unit_kerja_id' => $this->unit->id,
            'kode_sub_kegiatan' => '7.01.01.2.01.0001',
            'nama_sub_kegiatan' => 'Administrasi Umum',
            'kode_rekening' => '5.1.02.01.01.0024',
            'nama_rekening' => 'Belanja ATK',
            'pagu_murni' => 50000000.00,
            'pagu_perubahan' => 50000000.00,
            'kategori_belanja' => 'B.1',
            'is_leaf' => true,
        ]);

        $this->kasBulanan = AnggaranKasBulanan::create([
            'anggaran_rekening_id' => $this->rekening->id,
            'bulan' => 2,
            'alokasi_pagu' => 10000000.00,
            'terkunci_bulan' => 0.00,
            'realisasi_bulan' => 0.00,
        ]);

        $this->operator = User::factory()->create([
            'unit_kerja_id' => $this->unit->id,
            'role' => 'BPP',
        ]);
        $this->operator->assignRole('BPP');

        $this->otherOperator = User::factory()->create([
            'unit_kerja_id' => $this->unit->id,
            'role' => 'BPP',
        ]);
        $this->otherOperator->assignRole('BPP');
    }

    public function test_operator_dapat_mengedit_draft_dan_menghapus_lampiran(): void
    {
        $file1 = UploadedFile::fake()->create('nota_awal.pdf', 100, 'application/pdf');

        $createRes = $this->actingAs($this->operator)->post('/api/v1/receipts', [
            'anggaran_rekening_id' => $this->rekening->id,
            'bulan_anggaran' => 2,
            'tanggal_transaksi' => '2026-02-10',
            'uraian' => 'Belanja Kertas Awal',
            'nama_penerima' => 'Toko ATK Jaya',
            'items' => [
                ['nama_barang' => 'Kertas A4', 'volume' => 10, 'harga_satuan' => 50000],
            ],
            'files' => [$file1],
            'checklist_codes' => ['B.1.1'],
            'nama_dokumen' => ['Nota Pembelian Awal'],
        ]);

        $createRes->assertStatus(201);
        $kuitansiId = $createRes->json('data.id');
        $attachmentId = $createRes->json('data.kuitansi.lampiran.0.id');

        $this->assertDatabaseHas('kuitansi_lampiran', [
            'id' => $attachmentId,
            'checklist_code' => 'B.1.1',
            'nama_dokumen' => 'Nota Pembelian Awal',
        ]);

        // Hapus lampiran lama
        $delRes = $this->actingAs($this->operator)
            ->deleteJson("/api/v1/receipts/{$kuitansiId}/attachments/{$attachmentId}");
        $delRes->assertStatus(200);
        $this->assertDatabaseMissing('kuitansi_lampiran', ['id' => $attachmentId]);

        // Update draft dengan nominal baru & lampiran baru
        $file2 = UploadedFile::fake()->create('nota_revisi.pdf', 120, 'application/pdf');
        $updateRes = $this->actingAs($this->operator)->post("/api/v1/receipts/{$kuitansiId}/update", [
            'uraian' => 'Belanja Kertas Revisi',
            'nama_penerima' => 'Toko ATK Jaya',
            'items' => [
                ['nama_barang' => 'Kertas A4', 'volume' => 20, 'harga_satuan' => 50000],
            ],
            'files' => [$file2],
            'checklist_codes' => ['B.1.2'],
            'nama_dokumen' => ['Faktur Resmi'],
        ]);

        $updateRes->assertStatus(200);
        $this->assertEquals(1000000.0, (float) $updateRes->json('data.nominal_bruto'));
        $this->assertDatabaseHas('kuitansi_lampiran', [
            'kuitansi_id' => $kuitansiId,
            'checklist_code' => 'B.1.2',
            'nama_dokumen' => 'Faktur Resmi',
        ]);
    }

    public function test_revisi_minor_menolak_perubahan_nominal_bruto_dan_resubmit_tanpa_mengunci_ulang_pagu(): void
    {
        $kuitansi = Kuitansi::create([
            'nomor_kuitansi' => 'KW-2026-02-0001',
            'unit_kerja_id' => $this->unit->id,
            'anggaran_rekening_id' => $this->rekening->id,
            'user_id' => $this->operator->id,
            'bulan_anggaran' => 2,
            'tanggal_transaksi' => '2026-02-12',
            'uraian' => 'Belanja ATK',
            'nama_penerima' => 'CV Sumber Makmur',
            'nominal_bruto' => 1000000.00,
            'total_pajak' => 0.00,
            'nominal_neto' => 1000000.00,
            'status' => 'REVISI_MINOR',
        ]);

        $this->kasBulanan->update(['terkunci_bulan' => 1000000.00]);

        // Mencoba mengubah nominal bruto saat REVISI_MINOR -> harus 422
        $badUpdate = $this->actingAs($this->operator)->putJson("/api/v1/receipts/{$kuitansi->id}", [
            'uraian' => 'Ubah nominal diam-diam',
            'items' => [
                ['nama_barang' => 'Kertas A4', 'volume' => 30, 'harga_satuan' => 50000],
            ],
        ]);
        $badUpdate->assertStatus(422);

        // Edit uraian/lampiran dengan nominal bruto tetap -> harus 200
        $filePerbaikan = UploadedFile::fake()->create('lampiran_lengkap.pdf', 80, 'application/pdf');
        $goodUpdate = $this->actingAs($this->operator)->post("/api/v1/receipts/{$kuitansi->id}/update", [
            'uraian' => 'Perbaikan dokumen lampiran',
            'items' => [
                ['nama_barang' => 'Kertas A4', 'volume' => 20, 'harga_satuan' => 50000],
            ],
            'files' => [$filePerbaikan],
        ]);
        $goodUpdate->assertStatus(200);

        // Resubmit revisi minor -> kembali ke MENUNGGU_VERIFIKASI tanpa menambah terkunci_bulan
        $resubmit = $this->actingAs($this->operator)
            ->postJson("/api/v1/receipts/{$kuitansi->id}/resubmit-revision");
        $resubmit->assertStatus(200);
        $this->assertEquals('MENUNGGU_VERIFIKASI', $resubmit->json('data.status'));

        $this->kasBulanan->refresh();
        $this->assertEquals(1000000.00, (float) $this->kasBulanan->terkunci_bulan);
    }

    public function test_revisi_mayor_dapat_diedit_penuh_dan_operator_lain_ditolak_403(): void
    {
        $kuitansi = Kuitansi::create([
            'nomor_kuitansi' => 'KW-2026-02-0002',
            'unit_kerja_id' => $this->unit->id,
            'anggaran_rekening_id' => $this->rekening->id,
            'user_id' => $this->operator->id,
            'bulan_anggaran' => 2,
            'tanggal_transaksi' => '2026-02-14',
            'uraian' => 'Belanja ATK Mayor',
            'nama_penerima' => 'CV Sumber Makmur',
            'nominal_bruto' => 1000000.00,
            'total_pajak' => 0.00,
            'nominal_neto' => 1000000.00,
            'status' => 'REVISI_MAYOR',
        ]);

        // BPP unit kerja lain tidak boleh mengedit draft/revisi milik unit ini
        $otherUnit = UnitKerja::where('id', '!=', $this->unit->id)->first() ?? UnitKerja::create([
            'kode_unit' => '7.01.0.00.0.00.41.0099',
            'nama_unit' => 'Kelurahan Lain Test',
            'tipe' => 'KELURAHAN',
            'is_active' => true,
        ]);
        $this->otherOperator->update(['unit_kerja_id' => $otherUnit->id]);
        $forbidden = $this->actingAs($this->otherOperator->fresh())->putJson("/api/v1/receipts/{$kuitansi->id}", [
            'items' => [
                ['nama_barang' => 'Kertas A4', 'volume' => 5, 'harga_satuan' => 50000],
            ],
        ]);
        $forbidden->assertStatus(403);

        // Operator pembuat boleh ubah nominal pada REVISI_MAYOR
        $allowed = $this->actingAs($this->operator)->putJson("/api/v1/receipts/{$kuitansi->id}", [
            'items' => [
                ['nama_barang' => 'Kertas A4', 'volume' => 10, 'harga_satuan' => 50000],
            ],
        ]);
        $allowed->assertStatus(200);
        $this->assertEquals(500000.0, (float) $allowed->json('data.nominal_bruto'));
    }

    public function test_revisi_mayor_resubmit_clears_old_checklists_and_approval_metadata(): void
    {
        $this->seed(MasterChecklistSeeder::class);
        $verifikator = User::factory()->create(['unit_kerja_id' => $this->unit->id, 'role' => 'VERIFIKATOR']);
        $b1Item = MasterChecklistItem::where('kategori_belanja', 'B.1')->firstOrFail();

        $kuitansi = Kuitansi::create([
            'nomor_kuitansi' => 'KW-2026-02-RESET',
            'unit_kerja_id' => $this->unit->id,
            'anggaran_rekening_id' => $this->rekening->id,
            'user_id' => $this->operator->id,
            'bulan_anggaran' => 2,
            'tanggal_transaksi' => '2026-02-14',
            'uraian' => 'Revisi Mayor Reset',
            'nama_penerima' => 'CV Sumber Makmur',
            'nominal_bruto' => 500000.00,
            'total_pajak' => 0.00,
            'nominal_neto' => 500000.00,
            'status' => 'REVISI_MAYOR',
            'pptk_user_id' => $verifikator->id,
            'tanggal_pptk_approve' => now()->subDay(),
            'catatan_pptk' => 'Catatan PPTK lama',
            'verifikator_id' => $verifikator->id,
            'tanggal_verifikasi' => now()->subDay(),
            'catatan_verifikasi' => 'Catatan tolak mayor lama',
        ]);

        KuitansiLampiran::create([
            'kuitansi_id' => $kuitansi->id,
            'anggaran_rekening_id' => $this->rekening->id,
            'checklist_code' => 'B.1.4',
            'nama_dokumen' => 'Nota Baru',
            'file_path' => 'receipts/2026/02/reset.pdf',
            'file_name' => 'reset.pdf',
            'file_size' => 100,
            'mime_type' => 'application/pdf',
            'file_hash' => hash('sha256', 'reset-mayor'),
        ]);

        KuitansiVerifikasiChecklist::create([
            'kuitansi_id' => $kuitansi->id,
            'master_checklist_item_id' => $b1Item->id,
            'is_verified' => true,
            'status_kesesuaian' => 'SESUAI',
            'verified_by' => $verifikator->id,
            'verified_at' => now()->subDay(),
        ]);

        $this->actingAs($this->operator)
            ->postJson("/api/v1/receipts/{$kuitansi->id}/submit")
            ->assertOk();

        $fresh = $kuitansi->fresh();
        $this->assertEquals('MENUNGGU_PPTK', $fresh->status);
        $this->assertNull($fresh->pptk_user_id);
        $this->assertNull($fresh->tanggal_pptk_approve);
        $this->assertNull($fresh->catatan_verifikasi);
        $this->assertSame(0, $fresh->checklistVerifikasi()->count());
    }

    public function test_repeated_revisi_minor_preserves_sla_and_rejects_wrong_category_checklist(): void
    {
        $this->seed(MasterChecklistSeeder::class);
        $verifikator = User::factory()->create(['unit_kerja_id' => $this->unit->id, 'role' => 'VERIFIKATOR']);
        $originalSla = now()->addDays(2)->startOfSecond();

        $kuitansi = Kuitansi::create([
            'nomor_kuitansi' => 'KW-2026-02-SLA-KEEP',
            'unit_kerja_id' => $this->unit->id,
            'anggaran_rekening_id' => $this->rekening->id,
            'user_id' => $this->operator->id,
            'bulan_anggaran' => 2,
            'tanggal_transaksi' => '2026-02-14',
            'uraian' => 'Revisi Minor SLA',
            'nama_penerima' => 'CV Sumber Makmur',
            'nominal_bruto' => 500000.00,
            'total_pajak' => 0.00,
            'nominal_neto' => 500000.00,
            'status' => 'REVISI_MINOR',
            'tenggat_sla' => $originalSla,
        ]);

        KuitansiLampiran::create([
            'kuitansi_id' => $kuitansi->id,
            'anggaran_rekening_id' => $this->rekening->id,
            'checklist_code' => 'B.1.4',
            'nama_dokumen' => 'Nota SLA',
            'file_path' => 'receipts/2026/02/sla.pdf',
            'file_name' => 'sla.pdf',
            'file_size' => 100,
            'mime_type' => 'application/pdf',
            'file_hash' => hash('sha256', 'sla-keep'),
        ]);

        // REVISION_MINOR berulang mempertahankan tenggat_sla awal
        $this->actingAs($verifikator)->postJson("/api/v1/verification/{$kuitansi->id}/action", [
            'action' => 'REVISION_MINOR',
            'notes' => 'Tambahan catatan revisi',
        ])->assertOk();

        $this->assertEquals($originalSla->toIso8601String(), $kuitansi->fresh()->tenggat_sla?->toIso8601String());

        // Checklist item kategori B.2 pada kuitansi B.1 ditolak 422
        $b2Item = MasterChecklistItem::where('kategori_belanja', 'B.2')->firstOrFail();
        $this->actingAs($verifikator)->postJson("/api/v1/verification/{$kuitansi->id}/action", [
            'action' => 'REVISION_MINOR',
            'notes' => 'Salah kategori',
            'checklist_results' => [
                ['item_id' => $b2Item->id, 'status' => 'SESUAI'],
            ],
        ])->assertStatus(422);

        // Siklus REVISI_MINOR -> resubmit-revision -> REVISION_MINOR tetap mempertahankan tenggat_sla awal
        $this->actingAs($this->operator)->postJson("/api/v1/receipts/{$kuitansi->id}/resubmit-revision", [
            'notes' => 'Sudah diperbaiki',
        ])->assertOk();

        $this->assertSame('MENUNGGU_VERIFIKASI', $kuitansi->fresh()->status);

        $this->actingAs($verifikator)->postJson("/api/v1/verification/{$kuitansi->id}/action", [
            'action' => 'REVISION_MINOR',
            'notes' => 'Masih kurang lengkap',
        ])->assertOk();

        $this->assertEquals($originalSla->toIso8601String(), $kuitansi->fresh()->tenggat_sla?->toIso8601String());

        // CheckSlaBreachCommand hanya mencatat SLA_BREACHED satu kali secara atomik ketika tenggat lewat
        $kuitansi->update(['tenggat_sla' => now()->subHour()]);
        $this->artisan('sitaliti:check-sla')->assertSuccessful();
        $this->artisan('sitaliti:check-sla')->assertSuccessful();

        $this->assertSame(1, $kuitansi->riwayat()->where('action', 'SLA_BREACHED')->count());
    }

    public function test_revisi_minor_blocks_tax_option_mutation_and_preserves_settled_ntpn(): void
    {
        $verifikator = User::factory()->create([
            'unit_kerja_id' => $this->unit->id,
            'role' => 'VERIFIKATOR',
        ]);

        $createRes = $this->actingAs($this->operator)->postJson('/api/v1/receipts', [
            'anggaran_rekening_id' => $this->rekening->id,
            'bulan_anggaran' => 2,
            'tanggal_transaksi' => '2026-02-14',
            'uraian_belanja' => 'ATK PKP dengan NTPN',
            'nama_penerima' => 'CV Sumber Makmur',
            'npwp_penerima' => '123456789012345',
            'has_npwp' => true,
            'is_pkp' => true,
            'items' => [
                ['nama_barang' => 'Kertas HVS', 'volume' => 1, 'satuan' => 'Paket', 'harga_satuan' => 3330000],
            ],
        ])->assertStatus(201);

        $kuitansi = Kuitansi::findOrFail($createRes->json('data.id'));
        $pajakRow = $kuitansi->pajak()->where('kode_pajak', 'PPN_11')->firstOrFail();
        $pajakRow->update(['ntpn' => 'NTPN-REVISI-001', 'kode_billing' => 'BILL-001']);

        $kuitansi->update(['status' => 'REVISI_MINOR']);

        // Mengubah is_pkp saat REVISI_MINOR ditolak 422 dan NTPN tetap utuh
        $this->actingAs($this->operator)->putJson("/api/v1/receipts/{$kuitansi->id}", [
            'uraian_belanja' => 'ATK PKP Update',
            'is_pkp' => false,
            'items' => [
                ['nama_barang' => 'Kertas HVS', 'volume' => 1, 'satuan' => 'Paket', 'harga_satuan' => 3330000],
            ],
        ])->assertStatus(422);

        $this->assertSame('NTPN-REVISI-001', $pajakRow->fresh()->ntpn);

        // Update uraian yang sah saat REVISI_MINOR tetap menjaga NTPN
        $this->actingAs($this->operator)->putJson("/api/v1/receipts/{$kuitansi->id}", [
            'uraian_belanja' => 'ATK PKP Perbaikan Uraian',
            'items' => [
                ['nama_barang' => 'Kertas HVS', 'volume' => 1, 'satuan' => 'Paket', 'harga_satuan' => 3330000],
            ],
        ])->assertOk();

        $this->assertSame('NTPN-REVISI-001', $pajakRow->fresh()->ntpn);
        $this->assertNotNull($verifikator->id);
    }
}
