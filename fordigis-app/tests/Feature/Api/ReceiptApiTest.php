<?php

namespace Tests\Feature\Api;

use App\Models\AnggaranKasBulanan;
use App\Models\AnggaranRekening;
use App\Models\Kuitansi;
use App\Models\KuitansiLampiran;
use App\Models\SppdAssignment;
use App\Models\UnitKerja;
use App\Models\User;
use App\Services\ReceiptWorkflowService;
use App\Services\VerificationService;
use Database\Seeders\UnitKerjaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReceiptApiTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private UnitKerja $unit;

    private AnggaranRekening $rekening;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->seed(UnitKerjaSeeder::class);
        $this->unit = UnitKerja::where('tipe', 'KELURAHAN')->first() ?? UnitKerja::first();

        $this->user = User::factory()->create([
            'unit_kerja_id' => $this->unit->id,
            'role' => 'BPP',
        ]);

        $this->rekening = AnggaranRekening::create([
            'unit_kerja_id' => $this->unit->id,
            'kode_sub_kegiatan' => '7.01.01.2.01.0001',
            'nama_sub_kegiatan' => 'Penyusunan Dokumen Perencanaan Perangkat Daerah',
            'kode_rekening' => '5.1.02.01.001.00026',
            'nama_rekening' => 'Belanja Alat/Bahan untuk Kegiatan Kantor- Bahan Cetak',
            'pagu_murni' => 20000000.00,
            'pagu_perubahan' => 20000000.00,
            'kategori_belanja' => 'B1_ATK',
            'is_leaf' => true,
        ]);

        // Buat alokasi kas bulanan 12 bulan (1.500.000 per bulan)
        for ($m = 1; $m <= 12; $m++) {
            AnggaranKasBulanan::create([
                'anggaran_rekening_id' => $this->rekening->id,
                'bulan' => $m,
                'alokasi_pagu' => 15000000.00,
                'terkunci_bulan' => 0.00,
                'realisasi_bulan' => 0.00,
            ]);
        }
    }

    /**
     * Test endpoint POST /api/v1/receipts/validate-draft
     */
    public function test_validate_draft_menghasilkan_simulasi_pajak_dan_sisa_pagu(): void
    {
        $payload = [
            'anggaran_rekening_id' => (string) $this->rekening->id,
            'bulan_anggaran' => 2,
            'kategori_belanja' => 'B1_ATK',
            'has_npwp' => true,
            'items' => [
                [
                    'nama_barang' => 'Kertas Cover Bufalo',
                    'volume' => 20,
                    'satuan' => 'Pak',
                    'harga_satuan' => 111000, // Total = 2.220.000
                ],
            ],
        ];

        $response = $this->actingAs($this->user)
            ->postJson('/api/v1/receipts/validate-draft', $payload);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [
                    'total_belanja' => 2220000,
                    'is_exceeding_budget' => false,
                    'tax_calculation' => [
                        'dpp' => 2000000,
                        'ppn' => 220000,
                        'pph22' => 30000,
                        'total_pajak' => 250000,
                        'nilai_neto' => 1970000,
                    ],
                ],
            ]);
    }

    /**
     * Test endpoint POST /api/v1/receipts berhasil menyimpan draft beserta upload berkas
     */
    public function test_store_berhasil_menyimpan_draft_kuitansi_dan_lampiran(): void
    {
        $dummyFile = UploadedFile::fake()->create('nota_pembelian.pdf', 150, 'application/pdf');

        $payload = [
            'anggaran_rekening_id' => $this->rekening->id,
            'bulan_anggaran' => 2,
            'nomor_kuitansi' => 'KW-2026-02-0042',
            'nomor_bukti_toko' => 'INV-8899',
            'tanggal_transaksi' => '2026-02-14',
            'uraian' => 'Pengadaan Kertas Bahan Cetak Kegiatan',
            'nama_penerima' => 'CV Sinar Garut',
            'npwp_penerima' => '01.234.567.8-443.000',
            'metode_pembayaran' => 'NON_TUNAI_IBC',
            'items' => [
                [
                    'nama_barang' => 'Kertas Folio F4 70gr',
                    'volume' => 40,
                    'satuan' => 'Rim',
                    'harga_satuan' => 55500, // 2.220.000
                ],
            ],
            'files' => [$dummyFile],
        ];

        $response = $this->actingAs($this->user)
            ->postJson('/api/v1/receipts', $payload);

        $response->assertStatus(201)
            ->assertJson([
                'success' => true,
                'data' => [
                    'receipt_id' => 'KW-2026-02-0042',
                    'status' => 'DRAFT',
                    'nominal_bruto' => 2220000,
                    'total_pajak' => 250000,
                    'nominal_neto' => 1970000,
                ],
            ]);

        $this->assertDatabaseHas('kuitansi', [
            'nomor_kuitansi' => 'KW-2026-02-0042',
            'status' => 'DRAFT',
        ]);

        $this->assertDatabaseHas('kuitansi_lampiran', [
            'file_name' => 'nota_pembelian.pdf',
        ]);
    }

    /**
     * Test deteksi instan nota kembar via SHA-256 (HTTP 422 DUPLICATE_RECEIPT_ATTACHMENT)
     */
    public function test_penolakan_nota_kembar_via_sha256_menghasilkan_http_422(): void
    {
        $identicContent = 'INI_KONTEN_NOTA_ASLI_YANG_SAMA_PERSIS';
        $file1 = UploadedFile::fake()->createWithContent('nota_asli.pdf', $identicContent);
        $file2 = UploadedFile::fake()->createWithContent('nota_kembar_copy.pdf', $identicContent);

        // Upload pertama -> Sukses
        $payload1 = [
            'anggaran_rekening_id' => $this->rekening->id,
            'bulan_anggaran' => 2,
            'nomor_kuitansi' => 'KW-2026-02-0001',
            'tanggal_transaksi' => '2026-02-10',
            'uraian' => 'Kuitansi Pertama',
            'nama_penerima' => 'CV Sumber Makmur',
            'items' => [
                ['nama_barang' => 'Map Kertas', 'volume' => 10, 'satuan' => 'Pak', 'harga_satuan' => 50000],
            ],
            'files' => [$file1],
        ];

        $res1 = $this->actingAs($this->user)->postJson('/api/v1/receipts', $payload1);
        $res1->assertStatus(201);

        // Upload kedua dengan file kembar pada rekening yang sama -> DITOLAK HTTP 422
        $payload2 = [
            'anggaran_rekening_id' => $this->rekening->id,
            'bulan_anggaran' => 2,
            'nomor_kuitansi' => 'KW-2026-02-0002',
            'tanggal_transaksi' => '2026-02-12',
            'uraian' => 'Kuitansi Kedua Mencoba Mengunggah Nota Kembar',
            'nama_penerima' => 'CV Sumber Makmur',
            'items' => [
                ['nama_barang' => 'Map Plastik', 'volume' => 10, 'satuan' => 'Pak', 'harga_satuan' => 50000],
            ],
            'files' => [$file2],
        ];

        $res2 = $this->actingAs($this->user)->postJson('/api/v1/receipts', $payload2);
        $res2->assertStatus(422)
            ->assertJson([
                'success' => false,
                'error' => [
                    'code' => 'DUPLICATE_RECEIPT_ATTACHMENT',
                ],
            ]);
    }

    /**
     * Test submit kuitansi ke PPTK mengunci pagu anggaran
     */
    public function test_submit_kuitansi_mengunci_pagu_dan_status_menjadi_menunggu_pptk(): void
    {
        $kuitansi = Kuitansi::create([
            'nomor_kuitansi' => 'KW-2026-02-0099',
            'unit_kerja_id' => $this->unit->id,
            'anggaran_rekening_id' => $this->rekening->id,
            'user_id' => $this->user->id,
            'bulan_anggaran' => 2,
            'tanggal_transaksi' => '2026-02-15',
            'uraian' => 'Belanja ATK Siap Submit',
            'nama_penerima' => 'Toko Mitra',
            'nominal_bruto' => 1500000.00,
            'total_pajak' => 0.00,
            'nominal_neto' => 1500000.00,
            'status' => 'DRAFT',
        ]);

        KuitansiLampiran::create([
            'kuitansi_id' => $kuitansi->id,
            'anggaran_rekening_id' => $this->rekening->id,
            'nama_dokumen' => 'Nota Pembelian',
            'file_name' => 'nota_submit.pdf',
            'file_path' => 'lampiran/nota_submit.pdf',
            'file_size' => 1024,
            'mime_type' => 'application/pdf',
            'file_hash' => hash('sha256', 'nota-submit-fixture'),
        ]);

        $response = $this->actingAs($this->user)
            ->postJson("/api/v1/receipts/{$kuitansi->id}/submit");

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'data' => [
                    'id' => $kuitansi->id,
                    'status' => 'MENUNGGU_PPTK',
                ],
            ]);

        $this->assertEquals('MENUNGGU_PPTK', $kuitansi->fresh()->status);
        $this->assertNotNull($kuitansi->fresh()->tanggal_submit);
    }

    public function test_submit_kuitansi_tanpa_lampiran_ditolak_sebelum_kunci_pagu(): void
    {
        $kuitansi = Kuitansi::create([
            'nomor_kuitansi' => 'KW-2026-02-0100',
            'unit_kerja_id' => $this->unit->id,
            'anggaran_rekening_id' => $this->rekening->id,
            'user_id' => $this->user->id,
            'bulan_anggaran' => 2,
            'tanggal_transaksi' => '2026-02-15',
            'uraian' => 'Draft Tanpa Lampiran',
            'nama_penerima' => 'Toko Mitra',
            'nominal_bruto' => 1500000.00,
            'total_pajak' => 0.00,
            'nominal_neto' => 1500000.00,
            'status' => 'DRAFT',
        ]);

        try {
            app(ReceiptWorkflowService::class)->submitToPptk($kuitansi->id, $this->user);
            $this->fail('Seharusnya menolak submit tanpa lampiran.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('minimal 1 lampiran', $e->getMessage());
        }

        $this->actingAs($this->user)
            ->postJson("/api/v1/receipts/{$kuitansi->id}/submit")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_RECEIPT_STATE');

        $kas = AnggaranKasBulanan::where('anggaran_rekening_id', $this->rekening->id)
            ->where('bulan', 2)
            ->firstOrFail();
        $this->assertEquals(0.0, (float) $kas->terkunci_bulan);
    }

    /**
     * Test upload file dengan ekstensi terlarang (misal .exe / .sh) ditolak 422
     */
    public function test_upload_file_non_whitelisted_mime_ditolak_422(): void
    {
        $dangerousFile = UploadedFile::fake()->create('script.sh', 50, 'application/x-sh');

        $payload = [
            'anggaran_rekening_id' => $this->rekening->id,
            'bulan_anggaran' => 2,
            'nomor_kuitansi' => 'KW-2026-02-0999',
            'tanggal_transaksi' => '2026-02-14',
            'uraian' => 'Uji Upload File Berbahaya',
            'nama_penerima' => 'CV Hacking',
            'items' => [
                ['nama_barang' => 'Barang', 'volume' => 1, 'satuan' => 'Unit', 'harga_satuan' => 100000],
            ],
            'files' => [$dangerousFile],
        ];

        $response = $this->actingAs($this->user)->postJson('/api/v1/receipts', $payload);
        $response->assertStatus(422)
            ->assertJsonValidationErrors(['files.0']);
    }

    /**
     * Test operator ditolak 403 saat membuat kuitansi dengan rekening unit kerja lain
     */
    public function test_operator_ditolak_403_membuat_kuitansi_pada_rekening_unit_lain(): void
    {
        $otherUnit = UnitKerja::create([
            'kode_unit' => '7.01.0.00.0.00.42.0000',
            'nama_unit' => 'Kecamatan Lain',
            'singkatan' => 'LAIN',
            'is_active' => true,
        ]);

        $otherRekening = AnggaranRekening::create([
            'unit_kerja_id' => $otherUnit->id,
            'kode_sub_kegiatan' => '7.01.01.2.01.0002',
            'nama_sub_kegiatan' => 'Sub Kegiatan Unit Lain',
            'kode_rekening' => '5.1.02.01.001.00099',
            'nama_rekening' => 'Belanja Unit Lain',
            'pagu_murni' => 10000000.00,
            'pagu_perubahan' => 10000000.00,
            'kategori_belanja' => 'B1_ATK',
            'is_leaf' => true,
        ]);

        $operator = User::factory()->create([
            'unit_kerja_id' => $this->unit->id,
            'role' => 'OPERATOR',
        ]);

        $payload = [
            'anggaran_rekening_id' => $otherRekening->id,
            'bulan_anggaran' => 2,
            'nomor_kuitansi' => 'KW-2026-02-0777',
            'tanggal_transaksi' => '2026-02-14',
            'uraian' => 'Mencoba Akses Unit Lain',
            'nama_penerima' => 'CV Rekanan',
            'items' => [
                ['nama_barang' => 'Barang', 'volume' => 1, 'satuan' => 'Unit', 'harga_satuan' => 100000],
            ],
        ];

        $response = $this->actingAs($operator)->postJson('/api/v1/receipts', $payload);
        $response->assertStatus(403);
    }

    public function test_virgin_draft_delete_cleans_files_resets_sppd_assignment_and_blocks_recalled_drafts(): void
    {
        $createRes = $this->actingAs($this->user)->post('/api/v1/receipts', [
            'anggaran_rekening_id' => $this->rekening->id,
            'bulan_anggaran' => 2,
            'tanggal_transaksi' => '2026-02-10',
            'uraian' => 'Draft untuk dihapus',
            'nama_penerima' => 'Toko Test',
            'items' => [
                ['nama_barang' => 'Kertas', 'volume' => 1, 'satuan' => 'Rim', 'harga_satuan' => 100000],
            ],
            'files' => [UploadedFile::fake()->create('nota-hapus.pdf', 20, 'application/pdf')],
        ])->assertCreated();

        $kuitansiId = $createRes->json('data.id');
        $lampiranPath = KuitansiLampiran::where('kuitansi_id', $kuitansiId)->value('file_path');
        Storage::disk('local')->assertExists($lampiranPath);

        $assignmentDraft = SppdAssignment::create([
            'unit_kerja_id' => $this->unit->id,
            'user_id' => $this->user->id,
            'kuitansi_id' => $kuitansiId,
            'nomor_surat_tugas' => null,
            'maksud_perjalanan' => 'Tugas Tanpa ST',
            'tempat_berangkat' => 'Kelurahan',
            'tempat_tujuan' => 'Kecamatan',
            'tanggal_berangkat' => '2026-02-10',
            'tanggal_kembali' => '2026-02-10',
            'pemberi_perintah_nama' => 'Lurah',
            'pemberi_perintah_jabatan' => 'Lurah',
            'status' => 'SELESAI',
        ]);

        // Rekan satu unit (non-pembuat, non-verifikator) ditolak 403 menghapus draft orang lain
        $otherBpp = User::factory()->create(['unit_kerja_id' => $this->unit->id, 'role' => 'BPP']);
        $this->actingAs($otherBpp)->getJson("/api/v1/receipts/{$kuitansiId}")
            ->assertOk()
            ->assertJsonPath('data.can_mutate', true)
            ->assertJsonPath('data.can_delete', false);
        $this->actingAs($otherBpp)->deleteJson("/api/v1/receipts/{$kuitansiId}")->assertForbidden();

        // Pembuat asli mendapat can_delete = true dan berhasil menghapus virgin draft
        $this->actingAs($this->user)->getJson("/api/v1/receipts/{$kuitansiId}")
            ->assertOk()
            ->assertJsonPath('data.can_delete', true);
        $this->actingAs($this->user)->deleteJson("/api/v1/receipts/{$kuitansiId}")->assertOk();

        $this->assertDatabaseMissing('kuitansi', ['id' => $kuitansiId]);
        Storage::disk('local')->assertMissing($lampiranPath);
        $this->assertDatabaseHas('sppd_assignments', [
            'id' => $assignmentDraft->id,
            'kuitansi_id' => null,
            'status' => 'DRAFT',
        ]);

        // Draft yang pernah di-submit lalu di-recall tidak boleh dihapus permanen (422 ADR-007)
        $submittedRes = $this->actingAs($this->user)->post('/api/v1/receipts', [
            'anggaran_rekening_id' => $this->rekening->id,
            'bulan_anggaran' => 2,
            'tanggal_transaksi' => '2026-02-11',
            'uraian' => 'Draft disubmit lalu recall',
            'nama_penerima' => 'Toko Recall',
            'items' => [
                ['nama_barang' => 'Tinta', 'volume' => 1, 'satuan' => 'Botol', 'harga_satuan' => 150000],
            ],
            'files' => [UploadedFile::fake()->create('nota-recall.pdf', 20, 'application/pdf')],
        ])->assertCreated();

        $recalledId = $submittedRes->json('data.id');
        $this->actingAs($this->user)->postJson("/api/v1/receipts/{$recalledId}/submit")->assertOk();
        $this->actingAs($this->user)->postJson("/api/v1/receipts/{$recalledId}/recall", ['alasan' => 'Perbaiki nominal'])->assertOk();

        $this->actingAs($this->user)->deleteJson("/api/v1/receipts/{$recalledId}")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_RECEIPT_STATE');
    }

    /**
     * Test mode Belanja Rutin / Cukup Kuitansi pada B.1, partial update, penolakan B.3, dan kunci REVISI_MINOR.
     */
    public function test_cukup_kuitansi_persistence_category_guard_and_revisi_minor_lock(): void
    {
        // 1. Simpan kuitansi B.1 dengan is_cukup_kuitansi = true
        $res = $this->actingAs($this->user)->postJson('/api/v1/receipts', [
            'anggaran_rekening_id' => $this->rekening->id,
            'bulan_anggaran' => 2,
            'tanggal_transaksi' => '2026-02-15',
            'uraian' => 'Tagihan Listrik & Air Kantor',
            'nama_penerima' => 'PLN / PDAM',
            'is_cukup_kuitansi' => true,
            'items' => [
                ['nama_barang' => 'Listrik Bulan Februari', 'volume' => 1, 'satuan' => 'Bulan', 'harga_satuan' => 350000],
            ],
            'files' => [UploadedFile::fake()->create('struk-listrik.pdf', 20, 'application/pdf')],
        ])->assertCreated();

        $id = $res->json('data.id');
        $this->assertTrue((bool) Kuitansi::findOrFail($id)->is_cukup_kuitansi);

        // 2. Partial PUT tanpa is_cukup_kuitansi tetap mempertahankan nilai true
        $this->actingAs($this->user)->putJson("/api/v1/receipts/{$id}", [
            'uraian_belanja' => 'Tagihan Listrik & Air Kantor (Revisi Uraian)',
            'items' => [
                ['nama_barang' => 'Listrik Bulan Februari', 'volume' => 1, 'satuan' => 'Bulan', 'harga_satuan' => 350000],
            ],
        ])->assertOk();
        $this->assertTrue((bool) Kuitansi::findOrFail($id)->is_cukup_kuitansi);

        // 3. Kategori B.3 dengan is_cukup_kuitansi = true ditolak 422
        $rekB3 = AnggaranRekening::create([
            'unit_kerja_id' => $this->rekening->unit_kerja_id,
            'kode_sub_kegiatan' => '7.01.01.2.01.0088',
            'nama_sub_kegiatan' => 'Subkegiatan Honorarium',
            'kode_rekening' => '5.1.02.02.01.0003',
            'nama_rekening' => 'Honorarium Narasumber',
            'pagu_murni' => 10000000.00,
            'pagu_perubahan' => 10000000.00,
            'kategori_belanja' => 'B.3',
            'is_leaf' => true,
        ]);
        AnggaranKasBulanan::create([
            'anggaran_rekening_id' => $rekB3->id,
            'bulan' => 2,
            'alokasi_pagu' => 5000000.00,
            'terkunci_bulan' => 0.00,
            'realisasi_bulan' => 0.00,
        ]);

        $this->actingAs($this->user)->postJson('/api/v1/receipts', [
            'anggaran_rekening_id' => $rekB3->id,
            'bulan_anggaran' => 2,
            'tanggal_transaksi' => '2026-02-15',
            'uraian' => 'Honor Narasumber',
            'nama_penerima' => 'Narasumber',
            'is_cukup_kuitansi' => true,
            'items' => [
                ['nama_barang' => 'Honor', 'volume' => 1, 'satuan' => 'OJ', 'harga_satuan' => 500000],
            ],
        ])->assertStatus(422);

        // 4. Pada REVISI_MINOR, upaya mengubah is_cukup_kuitansi dari false ke true dikunci
        $normalKuitansi = Kuitansi::create([
            'unit_kerja_id' => $this->rekening->unit_kerja_id,
            'anggaran_rekening_id' => $this->rekening->id,
            'user_id' => $this->user->id,
            'nomor_kuitansi' => 'KW-REV-LOCK-01',
            'bulan_anggaran' => 2,
            'tanggal_transaksi' => '2026-02-16',
            'uraian' => 'ATK Normal',
            'nama_penerima' => 'Toko ATK',
            'nominal_bruto' => 200000.00,
            'total_pajak' => 0.00,
            'nominal_neto' => 200000.00,
            'is_cukup_kuitansi' => false,
            'status' => 'REVISI_MINOR',
        ]);

        $this->actingAs($this->user)->putJson("/api/v1/receipts/{$normalKuitansi->id}", [
            'uraian_belanja' => 'ATK Normal (Coba Bypass)',
            'is_cukup_kuitansi' => true,
            'items' => [
                ['nama_barang' => 'Kertas', 'volume' => 4, 'satuan' => 'Rim', 'harga_satuan' => 50000],
            ],
        ])->assertOk();

        $this->assertFalse((bool) $normalKuitansi->fresh()->is_cukup_kuitansi);
    }

    public function test_has_npwp_string_one_with_empty_npwp_returns_422(): void
    {
        $this->actingAs($this->user)->post('/api/v1/receipts', [
            'anggaran_rekening_id' => $this->rekening->id,
            'bulan_anggaran' => 2,
            'tanggal_transaksi' => '2026-02-15',
            'uraian' => 'Belanja ATK',
            'nama_penerima' => 'Toko ATK',
            'has_npwp' => '1',
            'npwp_penerima' => '',
            'items' => [
                ['nama_barang' => 'Kertas A4', 'volume' => 1, 'satuan' => 'Rim', 'harga_satuan' => 50000],
            ],
        ], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_non_numeric_unit_filter_does_not_500_and_pure_numeric_custom_nomor_is_rejected(): void
    {
        $verifikator = User::factory()->create([
            'unit_kerja_id' => $this->unit->id,
            'role' => 'VERIFIKATOR',
        ]);

        $this->actingAs($verifikator)
            ->getJson('/api/v1/receipts?unit_kerja_id=abc')
            ->assertOk();

        $this->actingAs($this->user)
            ->postJson('/api/v1/receipts', [
                'anggaran_rekening_id' => $this->rekening->id,
                'bulan_anggaran' => 2,
                'nomor_kuitansi' => '12345',
                'tanggal_transaksi' => '2026-02-15',
                'uraian' => 'Nomor Murni Angka',
                'nama_penerima' => 'Toko ATK',
                'items' => [
                    ['nama_barang' => 'Kertas A4', 'volume' => 1, 'satuan' => 'Rim', 'harga_satuan' => 50000],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['nomor_kuitansi']);
    }

    public function test_api_responses_include_security_headers_and_verification_get_queue_returns_empty_array_for_missing_user(): void
    {
        $response = $this->actingAs($this->user)
            ->getJson('/api/v1/receipts')
            ->assertOk();

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');

        $queue = app(VerificationService::class)->getQueue(999999999, 'VERIFIKATOR');
        $this->assertSame([], $queue);
    }
}
