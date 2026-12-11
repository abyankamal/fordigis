<?php

namespace Tests\Feature\Sppd;

use App\Models\AnggaranKasBulanan;
use App\Models\AnggaranRekening;
use App\Models\Kuitansi;
use App\Models\KuitansiLampiran;
use App\Models\KuitansiSppdPeserta;
use App\Models\Pegawai;
use App\Models\SppdAssignment;
use App\Models\UnitKerja;
use App\Models\User;
use App\Services\SppdScheduleService;
use Database\Seeders\UnitKerjaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SppdScheduleConflictTest extends TestCase
{
    use RefreshDatabase;

    private UnitKerja $unitA;

    private UnitKerja $unitB;

    private User $bppA;

    private User $verifikator;

    private AnggaranRekening $rekA1;

    private AnggaranRekening $rekA2;

    private AnggaranRekening $rekB1;

    private Pegawai $pegawai1;

    private Pegawai $pegawaiInactive;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->seed(UnitKerjaSeeder::class);
        $units = UnitKerja::where('tipe', 'KELURAHAN')->take(2)->get();
        $this->unitA = $units[0];
        $this->unitB = $units[1];

        $this->bppA = User::factory()->create(['role' => 'BPP', 'unit_kerja_id' => $this->unitA->id]);
        $this->verifikator = User::factory()->create(['role' => 'VERIFIKATOR', 'unit_kerja_id' => $this->unitA->id]);

        $this->rekA1 = $this->createSppdRekening($this->unitA, '7.01.01.2.01.0001', 'B.4');
        $this->rekA2 = $this->createSppdRekening($this->unitA, '7.01.01.2.01.0002', 'B4_PERJADIN');
        $this->rekB1 = $this->createSppdRekening($this->unitB, '7.01.01.2.02.0001', 'B.4');

        $this->pegawai1 = Pegawai::create([
            'unit_kerja_id' => $this->unitA->id,
            'nip' => '198501012010011001',
            'nama' => 'Budi Santoso',
            'is_active' => true,
        ]);

        $this->pegawaiInactive = Pegawai::create([
            'unit_kerja_id' => $this->unitA->id,
            'nip' => '198501012010011099',
            'nama' => 'Pegawai Nonaktif',
            'is_active' => false,
        ]);
    }

    private function createSppdRekening(UnitKerja $unit, string $kodeSub, string $kategori): AnggaranRekening
    {
        $rek = AnggaranRekening::create([
            'unit_kerja_id' => $unit->id,
            'kode_sub_kegiatan' => $kodeSub,
            'nama_sub_kegiatan' => "Subkeg {$kodeSub}",
            'kode_rekening' => '5.1.02.04.01.0001',
            'nama_rekening' => 'Belanja Perjalanan Dinas',
            'pagu_murni' => 50000000,
            'pagu_perubahan' => 50000000,
            'kategori_belanja' => $kategori,
            'is_leaf' => true,
        ]);

        for ($m = 1; $m <= 12; $m++) {
            AnggaranKasBulanan::create([
                'anggaran_rekening_id' => $rek->id,
                'bulan' => $m,
                'alokasi_pagu' => 10000000,
                'realisasi_sp2d' => 0,
                'terkunci_bulan' => 0,
            ]);
        }

        return $rek;
    }

    private function baseReceiptPayload(AnggaranRekening $rekening, array $peserta): array
    {
        return [
            'anggaran_rekening_id' => $rekening->id,
            'bulan_anggaran' => 5,
            'tanggal_transaksi' => '2026-05-10',
            'nama_penerima' => 'Budi Santoso',
            'uraian_belanja' => 'Perjalanan Dinas',
            'items' => [
                ['nama_barang' => 'Uang Harian', 'volume' => 1, 'satuan' => 'OH', 'harga_satuan' => 300000],
            ],
            'sppd_peserta_synced' => true,
            'sppd_peserta' => $peserta,
        ];
    }

    public function test_conflict_is_rejected_across_sub_kegiatan_and_unit_kerja_while_adjacent_dates_allowed(): void
    {
        // Kuitansi 1: 10-12 Mei 2026
        $this->actingAs($this->bppA)
            ->postJson('/api/v1/receipts', $this->baseReceiptPayload($this->rekA1, [
                [
                    'pegawai_id' => $this->pegawai1->id,
                    'tanggal_berangkat' => '2026-05-10',
                    'tanggal_pulang' => '2026-05-12',
                    'tujuan' => 'Bandung',
                ],
            ]))
            ->assertCreated();

        // Bentrok lintas Sub Kegiatan (rekA2 berkategori B4_PERJADIN) pada 12-13 Mei (irisan 1 hari)
        $this->actingAs($this->bppA)
            ->postJson('/api/v1/receipts', $this->baseReceiptPayload($this->rekA2, [
                [
                    'pegawai_id' => $this->pegawai1->id,
                    'tanggal_berangkat' => '2026-05-12',
                    'tanggal_pulang' => '2026-05-13',
                ],
            ]))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'SPPD_SCHEDULE_CONFLICT');

        // Bentrok lintas Unit Kerja (rekB1 oleh Verifikator) pada 11 Mei (1 hari di dalam rentang)
        $this->actingAs($this->verifikator)
            ->postJson('/api/v1/receipts', $this->baseReceiptPayload($this->rekB1, [
                [
                    'pegawai_id' => $this->pegawai1->id,
                    'tanggal_berangkat' => '2026-05-11',
                    'tanggal_pulang' => '2026-05-11',
                ],
            ]))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'SPPD_SCHEDULE_CONFLICT');

        // Tanggal bersebelahan (13 Mei) diperbolehkan
        $this->actingAs($this->bppA)
            ->postJson('/api/v1/receipts', $this->baseReceiptPayload($this->rekA2, [
                [
                    'pegawai_id' => $this->pegawai1->id,
                    'tanggal_berangkat' => '2026-05-13',
                    'tanggal_pulang' => '2026-05-14',
                ],
            ]))
            ->assertCreated();
    }

    public function test_ditolak_and_revisi_mayor_receipts_do_not_block_schedule(): void
    {
        $kuitansi = Kuitansi::create([
            'nomor_kuitansi' => 'KW-2026-05-0010',
            'unit_kerja_id' => $this->unitA->id,
            'anggaran_rekening_id' => $this->rekA1->id,
            'user_id' => $this->bppA->id,
            'bulan_anggaran' => 5,
            'tanggal_transaksi' => '2026-05-10',
            'uraian' => 'Perjadin Ditolak',
            'nama_penerima' => 'Budi Santoso',
            'nominal_bruto' => 300000,
            'total_pajak' => 0,
            'nominal_neto' => 300000,
            'status' => 'REVISI_MAYOR',
        ]);

        KuitansiSppdPeserta::create([
            'kuitansi_id' => $kuitansi->id,
            'pegawai_id' => $this->pegawai1->id,
            'tanggal_berangkat' => '2026-05-10',
            'tanggal_pulang' => '2026-05-12',
        ]);

        $this->actingAs($this->bppA)
            ->postJson('/api/v1/receipts', $this->baseReceiptPayload($this->rekA2, [
                [
                    'pegawai_id' => $this->pegawai1->id,
                    'tanggal_berangkat' => '2026-05-10',
                    'tanggal_pulang' => '2026-05-12',
                ],
            ]))
            ->assertCreated();
    }

    public function test_submit_returns_422_instead_of_500_when_schedule_conflicts(): void
    {
        // Kuitansi A aktif (DRAFT) memakai 10-12 Mei
        $this->actingAs($this->bppA)
            ->postJson('/api/v1/receipts', $this->baseReceiptPayload($this->rekA1, [
                [
                    'pegawai_id' => $this->pegawai1->id,
                    'tanggal_berangkat' => '2026-05-10',
                    'tanggal_pulang' => '2026-05-12',
                ],
            ]))
            ->assertCreated();

        // Kuitansi B berstatus REVISI_MAYOR (tidak memblokir) lalu akan disubmit ulang
        $kuitansiB = Kuitansi::create([
            'nomor_kuitansi' => 'KW-2026-05-0020',
            'unit_kerja_id' => $this->unitA->id,
            'anggaran_rekening_id' => $this->rekA2->id,
            'user_id' => $this->bppA->id,
            'bulan_anggaran' => 5,
            'tanggal_transaksi' => '2026-05-11',
            'uraian' => 'Perjadin Bentrok Saat Submit',
            'nama_penerima' => 'Budi Santoso',
            'nominal_bruto' => 300000,
            'total_pajak' => 0,
            'nominal_neto' => 300000,
            'status' => 'REVISI_MAYOR',
            'sppd_foto_path' => 'sppd-photos/2026/05/dummy.jpg',
        ]);

        KuitansiLampiran::create([
            'kuitansi_id' => $kuitansiB->id,
            'anggaran_rekening_id' => $this->rekA2->id,
            'checklist_code' => 'B.4.1',
            'nama_dokumen' => 'Surat Tugas',
            'file_path' => 'lampiran/dummy.pdf',
            'file_name' => 'dummy.pdf',
            'file_size' => 1024,
            'mime_type' => 'application/pdf',
            'file_hash' => hash('sha256', 'dummy-content'),
        ]);

        KuitansiSppdPeserta::create([
            'kuitansi_id' => $kuitansiB->id,
            'pegawai_id' => $this->pegawai1->id,
            'tanggal_berangkat' => '2026-05-11',
            'tanggal_pulang' => '2026-05-11',
        ]);

        $this->actingAs($this->bppA)
            ->postJson("/api/v1/receipts/{$kuitansiB->id}/submit")
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'SPPD_SCHEDULE_CONFLICT');
    }

    public function test_partial_update_and_edit_preserve_participants_and_photos_and_reject_duplicates_or_inactive(): void
    {
        $foto = UploadedFile::fake()->image('peserta.jpg');

        $createRes = $this->actingAs($this->bppA)
            ->post('/api/v1/receipts', [
                'anggaran_rekening_id' => $this->rekA1->id,
                'bulan_anggaran' => 5,
                'tanggal_transaksi' => '2026-05-15',
                'nama_penerima' => 'Budi Santoso',
                'items' => [
                    ['nama_barang' => 'Uang Harian', 'volume' => 1, 'satuan' => 'OH', 'harga_satuan' => 300000],
                ],
                'sppd_peserta_synced' => '1',
                'sppd_peserta' => [
                    [
                        'pegawai_id' => $this->pegawai1->id,
                        'tanggal_berangkat' => '2026-05-15',
                        'tanggal_pulang' => '2026-05-16',
                        'foto' => $foto,
                    ],
                ],
            ])
            ->assertCreated();

        $receiptId = $createRes->json('data.id');
        $originalFotoPath = KuitansiSppdPeserta::where('kuitansi_id', $receiptId)->value('foto_path');
        $this->assertNotNull($originalFotoPath);

        // Partial update tanpa key sppd_peserta tidak boleh menghapus peserta
        $this->actingAs($this->bppA)
            ->putJson("/api/v1/receipts/{$receiptId}", [
                'is_sewa_kendaraan' => true,
                'items' => [
                    ['nama_barang' => 'Uang Harian', 'volume' => 1, 'satuan' => 'OH', 'harga_satuan' => 300000],
                ],
            ])
            ->assertOk();

        $this->assertDatabaseHas('kuitansi_sppd_peserta', [
            'kuitansi_id' => $receiptId,
            'pegawai_id' => $this->pegawai1->id,
            'foto_path' => $originalFotoPath,
        ]);

        // Edit dengan sppd_peserta_synced=1 tanpa upload foto baru tetap mempertahankan foto eksisting
        $this->actingAs($this->bppA)
            ->putJson("/api/v1/receipts/{$receiptId}", $this->baseReceiptPayload($this->rekA1, [
                [
                    'pegawai_id' => $this->pegawai1->id,
                    'tanggal_berangkat' => '2026-05-15',
                    'tanggal_pulang' => '2026-05-17',
                ],
            ]))
            ->assertOk();

        $this->assertDatabaseHas('kuitansi_sppd_peserta', [
            'kuitansi_id' => $receiptId,
            'pegawai_id' => $this->pegawai1->id,
            'foto_path' => $originalFotoPath,
        ]);

        // Duplikat pegawai dalam 1 kuitansi ditolak
        $this->actingAs($this->bppA)
            ->postJson('/api/v1/receipts', $this->baseReceiptPayload($this->rekA2, [
                ['pegawai_id' => $this->pegawai1->id, 'tanggal_berangkat' => '2026-05-20', 'tanggal_pulang' => '2026-05-20'],
                ['pegawai_id' => $this->pegawai1->id, 'tanggal_berangkat' => '2026-05-21', 'tanggal_pulang' => '2026-05-21'],
            ]))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'SPPD_SCHEDULE_CONFLICT');

        // Pegawai nonaktif ditolak
        $this->actingAs($this->bppA)
            ->postJson('/api/v1/receipts', $this->baseReceiptPayload($this->rekA2, [
                ['pegawai_id' => $this->pegawaiInactive->id, 'tanggal_berangkat' => '2026-05-22', 'tanggal_pulang' => '2026-05-22'],
            ]))
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'INACTIVE_PEGAWAI');
    }

    public function test_find_conflicts_normalizes_non_ymd_dates(): void
    {
        $this->actingAs($this->bppA)
            ->postJson('/api/v1/receipts', $this->baseReceiptPayload($this->rekA1, [
                [
                    'pegawai_id' => $this->pegawai1->id,
                    'tanggal_berangkat' => '2026-06-10',
                    'tanggal_pulang' => '2026-06-12',
                ],
            ]))
            ->assertCreated();

        $service = app(SppdScheduleService::class);
        $conflicts = $service->findConflicts([
            [
                'pegawai_id' => $this->pegawai1->id,
                'tanggal_berangkat' => '2026-06-11T08:00:00+07:00',
                'tanggal_pulang' => '13-06-2026',
            ],
        ]);

        $this->assertNotEmpty($conflicts);
        $this->assertSame('SCHEDULE_OVERLAP', $conflicts[0]['type']);
    }

    public function test_sppd_assignment_request_rejects_manual_selesai_and_inactive_pegawai(): void
    {
        $basePayload = [
            'maksud_perjalanan' => 'Perjalanan Dinas Tes',
            'tempat_berangkat' => 'Garut',
            'tempat_tujuan' => 'Bandung',
            'tanggal_berangkat' => '2026-06-20',
            'tanggal_kembali' => '2026-06-21',
            'peserta' => [
                ['pegawai_id' => $this->pegawai1->id],
            ],
        ];

        $this->actingAs($this->bppA)
            ->postJson('/api/v1/sppd-assignments', array_merge($basePayload, ['status' => 'SELESAI']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->actingAs($this->bppA)
            ->postJson('/api/v1/sppd-assignments', array_merge($basePayload, [
                'peserta' => [
                    ['pegawai_id' => $this->pegawaiInactive->id],
                ],
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['peserta.0.pegawai_id']);
    }

    public function test_check_conflict_endpoints_reject_foreign_unit_pegawai_and_redact_cross_unit_metadata(): void
    {
        $unitB = UnitKerja::create([
            'kode_unit' => '7.01.02',
            'nama_unit' => 'Kelurahan Sukakarya',
            'tipe' => 'KELURAHAN',
            'is_active' => true,
        ]);

        $pegawaiUnitB = Pegawai::create([
            'unit_kerja_id' => $unitB->id,
            'nama' => 'Pegawai Unit B',
            'nip' => '199202022020121002',
            'jabatan' => 'Staf',
            'golongan' => 'III/a',
            'is_active' => true,
        ]);

        // BPP Unit A ditolak 403 saat mengecek pegawai Unit B
        $this->actingAs($this->bppA)
            ->postJson('/api/v1/sppd/check-conflict', [
                'sppd_peserta' => [
                    [
                        'pegawai_id' => $pegawaiUnitB->id,
                        'tanggal_berangkat' => '2026-07-01',
                        'tanggal_pulang' => '2026-07-02',
                    ],
                ],
            ])
            ->assertForbidden();

        $this->actingAs($this->bppA)
            ->postJson('/api/v1/sppd-assignments/check-conflicts', [
                'tanggal_berangkat' => '2026-07-01',
                'tanggal_kembali' => '2026-07-02',
                'peserta' => [
                    ['pegawai_id' => $pegawaiUnitB->id],
                ],
            ])
            ->assertForbidden();

        // Jika pegawai Unit A bentrok dengan kuitansi Unit B, metadata Unit B tetap ter-redaksi
        $rekB = AnggaranRekening::create([
            'unit_kerja_id' => $unitB->id,
            'kode_sub_kegiatan' => '7.01.02.2.01.0001',
            'nama_sub_kegiatan' => 'Sub Kegiatan Rahasia B',
            'kode_rekening' => '5.1.02.04.01.0001',
            'nama_rekening' => 'Belanja Perjadin',
            'pagu_murni' => 10000000,
            'pagu_perubahan' => 10000000,
            'kategori_belanja' => 'B.4',
            'is_leaf' => true,
        ]);

        $userB = User::factory()->create(['unit_kerja_id' => $unitB->id, 'role' => 'BPP']);
        $kuitansiB = Kuitansi::create([
            'nomor_kuitansi' => 'KW-RAHASIA-B-001',
            'unit_kerja_id' => $unitB->id,
            'anggaran_rekening_id' => $rekB->id,
            'user_id' => $userB->id,
            'bulan_anggaran' => 7,
            'tanggal_transaksi' => '2026-07-05',
            'uraian' => 'Perjadin Unit B',
            'nama_penerima' => 'Pelaksana',
            'nominal_bruto' => 250000,
            'total_pajak' => 0,
            'nominal_neto' => 250000,
            'status' => 'MENUNGGU_VERIFIKASI',
        ]);

        KuitansiSppdPeserta::create([
            'kuitansi_id' => $kuitansiB->id,
            'pegawai_id' => $this->pegawai1->id,
            'tanggal_berangkat' => '2026-07-05',
            'tanggal_pulang' => '2026-07-06',
        ]);

        $res = $this->actingAs($this->bppA)
            ->postJson('/api/v1/sppd/check-conflict', [
                'sppd_peserta' => [
                    [
                        'pegawai_id' => $this->pegawai1->id,
                        'tanggal_berangkat' => '2026-07-05',
                        'tanggal_pulang' => '2026-07-06',
                    ],
                ],
            ])
            ->assertOk();

        $conflict = $res->json('data.conflicts.0');
        $this->assertNull($conflict['kuitansi_id']);
        $this->assertNull($conflict['nomor_kuitansi']);
        $this->assertNull($conflict['sub_kegiatan']);
        $this->assertStringNotContainsString('KW-RAHASIA-B-001', $conflict['message']);
    }

    public function test_store_sppd_assignment_rejects_foreign_unit_pegawai_and_linked_receipt_blocks_empty_peserta(): void
    {
        $pegawaiUnitB = Pegawai::create([
            'unit_kerja_id' => $this->unitB->id,
            'nip' => '198501012010011002',
            'nama' => 'Pegawai Unit B',
            'is_active' => true,
        ]);

        // Kelurahan A dilarang menyisipkan pegawai unit lain saat store assignment
        $this->actingAs($this->bppA)
            ->postJson('/api/v1/sppd-assignments', [
                'maksud_perjalanan' => 'IDOR Test',
                'tempat_berangkat' => 'Garut',
                'tempat_tujuan' => 'Bandung',
                'tanggal_berangkat' => '2026-08-01',
                'tanggal_kembali' => '2026-08-02',
                'pemberi_perintah_nama' => 'Lurah A',
                'pemberi_perintah_jabatan' => 'Lurah',
                'peserta' => [
                    ['pegawai_id' => $pegawaiUnitB->id],
                ],
            ])
            ->assertStatus(403);

        // Kuitansi tertaut SPPD assignment tidak boleh dihapus pesertanya via sppd_peserta: []
        $createRes = $this->actingAs($this->bppA)
            ->post('/api/v1/receipts', [
                'anggaran_rekening_id' => $this->rekA1->id,
                'bulan_anggaran' => 8,
                'tanggal_transaksi' => '2026-08-05',
                'nama_penerima' => 'Pegawai A',
                'items' => [
                    ['nama_barang' => 'Uang Harian', 'volume' => 1, 'satuan' => 'OH', 'harga_satuan' => 250000],
                ],
                'sppd_peserta_synced' => '1',
                'sppd_peserta' => [
                    [
                        'pegawai_id' => $this->pegawai1->id,
                        'tanggal_berangkat' => '2026-08-05',
                        'tanggal_pulang' => '2026-08-06',
                    ],
                ],
            ])
            ->assertCreated();

        $receiptId = $createRes->json('data.id');

        $assignment = SppdAssignment::create([
            'unit_kerja_id' => $this->unitA->id,
            'user_id' => $this->bppA->id,
            'anggaran_rekening_id' => $this->rekA1->id,
            'kuitansi_id' => $receiptId,
            'maksud_perjalanan' => 'Perjalanan Tertaut',
            'tempat_berangkat' => 'Garut',
            'tempat_tujuan' => 'Tasikmalaya',
            'tanggal_berangkat' => '2026-08-05',
            'tanggal_kembali' => '2026-08-06',
            'pemberi_perintah_nama' => 'Lurah A',
            'pemberi_perintah_jabatan' => 'Lurah',
            'status' => 'SELESAI',
        ]);

        $this->actingAs($this->bppA)
            ->putJson("/api/v1/receipts/{$receiptId}", [
                'sppd_peserta_synced' => true,
                'sppd_peserta' => [],
                'items' => [
                    ['nama_barang' => 'Uang Harian', 'volume' => 1, 'satuan' => 'OH', 'harga_satuan' => 250000],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'SPPD_SCHEDULE_CONFLICT');

        $this->assertSame(1, KuitansiSppdPeserta::where('kuitansi_id', $receiptId)->count());
        $this->assertNotNull($assignment->id);
    }

    public function test_update_sppd_assignment_allows_existing_inactive_pegawai_and_redacts_cross_unit_write_conflicts(): void
    {
        $createRes = $this->actingAs($this->bppA)
            ->postJson('/api/v1/sppd-assignments', [
                'maksud_perjalanan' => 'Rapat Koordinasi',
                'tempat_berangkat' => 'Garut',
                'tempat_tujuan' => 'Bandung',
                'tanggal_berangkat' => '2026-09-01',
                'tanggal_kembali' => '2026-09-02',
                'pemberi_perintah_nama' => 'Lurah A',
                'pemberi_perintah_jabatan' => 'Lurah',
                'peserta' => [
                    ['pegawai_id' => $this->pegawai1->id],
                ],
            ])
            ->assertCreated();

        $assignmentId = $createRes->json('data.id');

        // Nonaktifkan pegawai1 setelah assignment dibuat
        $this->pegawai1->update(['is_active' => false]);

        // Edit assignment dengan peserta eksisting yang kini nonaktif harus tetap diizinkan
        $this->actingAs($this->bppA)
            ->putJson("/api/v1/sppd-assignments/{$assignmentId}", [
                'maksud_perjalanan' => 'Rapat Koordinasi (Updated)',
                'tempat_berangkat' => 'Garut',
                'tempat_tujuan' => 'Bandung',
                'tanggal_berangkat' => '2026-09-01',
                'tanggal_kembali' => '2026-09-02',
                'pemberi_perintah_nama' => 'Lurah A',
                'pemberi_perintah_jabatan' => 'Lurah',
                'peserta' => [
                    ['pegawai_id' => $this->pegawai1->id],
                ],
            ])
            ->assertOk();

        // Menambahkan peserta BARU yang nonaktif tetap ditolak 422
        $this->actingAs($this->bppA)
            ->putJson("/api/v1/sppd-assignments/{$assignmentId}", [
                'maksud_perjalanan' => 'Tambah Nonaktif Baru',
                'tempat_berangkat' => 'Garut',
                'tempat_tujuan' => 'Bandung',
                'tanggal_berangkat' => '2026-09-01',
                'tanggal_kembali' => '2026-09-02',
                'pemberi_perintah_nama' => 'Lurah A',
                'pemberi_perintah_jabatan' => 'Lurah',
                'peserta' => [
                    ['pegawai_id' => $this->pegawai1->id],
                    ['pegawai_id' => $this->pegawaiInactive->id],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['peserta.1.pegawai_id']);

        // 1. POST /api/v1/receipts menolak pegawai unit lain dengan 403
        $pegawaiUnitB = Pegawai::create([
            'unit_kerja_id' => $this->unitB->id,
            'nip' => '198601012010011099',
            'nama' => 'Pegawai Asing Unit B',
            'is_active' => true,
        ]);

        $this->actingAs($this->bppA)
            ->postJson('/api/v1/receipts', $this->baseReceiptPayload($this->rekA1, [
                [
                    'pegawai_id' => $pegawaiUnitB->id,
                    'tanggal_berangkat' => '2026-09-10',
                    'tanggal_pulang' => '2026-09-11',
                ],
            ]))
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');

        // 2. Write path SPPD assignment oleh Kelurahan meredaksi nomor/sub-kegiatan kuitansi unit lain
        $this->pegawai1->update(['is_active' => true]);

        $kuitansiUnitB = Kuitansi::create([
            'unit_kerja_id' => $this->unitB->id,
            'anggaran_rekening_id' => $this->rekB1->id,
            'user_id' => $this->verifikator->id,
            'nomor_kuitansi' => 'KW-RAHASIA-WRITE-B',
            'bulan_anggaran' => 9,
            'tanggal_transaksi' => '2026-09-15',
            'uraian' => 'SPPD Unit B Rahasia',
            'nama_penerima' => 'Pelaksana',
            'nominal_bruto' => 300000,
            'total_pajak' => 0,
            'nominal_neto' => 300000,
            'status' => 'MENUNGGU_VERIFIKASI',
        ]);

        KuitansiSppdPeserta::create([
            'kuitansi_id' => $kuitansiUnitB->id,
            'pegawai_id' => $this->pegawai1->id,
            'tanggal_berangkat' => '2026-09-15',
            'tanggal_pulang' => '2026-09-16',
        ]);

        $conflictRes = $this->actingAs($this->bppA)
            ->postJson('/api/v1/sppd-assignments', [
                'maksud_perjalanan' => 'Bentrok Lintas Unit',
                'tempat_berangkat' => 'Garut',
                'tempat_tujuan' => 'Bandung',
                'tanggal_berangkat' => '2026-09-15',
                'tanggal_kembali' => '2026-09-16',
                'pemberi_perintah_nama' => 'Lurah A',
                'pemberi_perintah_jabatan' => 'Lurah',
                'peserta' => [
                    ['pegawai_id' => $this->pegawai1->id],
                ],
            ])
            ->assertStatus(422);

        $this->assertStringNotContainsString('KW-RAHASIA-WRITE-B', $conflictRes->getContent());
        $this->assertStringNotContainsString('Subkeg 7.01.01.2.02.0001', $conflictRes->getContent());
    }
}
