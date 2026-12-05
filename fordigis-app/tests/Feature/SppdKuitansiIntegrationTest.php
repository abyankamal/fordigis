<?php

namespace Tests\Feature;

use App\Models\AnggaranRekening;
use App\Models\Kuitansi;
use App\Models\Pegawai;
use App\Models\SppdAssignment;
use App\Models\UnitKerja;
use App\Models\User;
use App\Services\SppdReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SppdKuitansiIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function seedEnvironment(): array
    {
        $unit = UnitKerja::create([
            'kode_unit' => '7.01.0.00.0.00.41.0000',
            'nama_unit' => 'Kecamatan Tarogong Kidul',
            'tipe' => 'KECAMATAN',
            'pejabat_nama' => 'AHMAD MAWARDI,AP,.SE',
            'pejabat_jabatan' => 'Camat Tarogong Kidul',
            'is_active' => true,
        ]);

        $operator = User::factory()->create(['role' => 'BP', 'unit_kerja_id' => $unit->id]);

        $rekeningSppd = AnggaranRekening::create([
            'unit_kerja_id' => $unit->id,
            'tahun_anggaran' => 2026,
            'kode_sub_kegiatan' => '7.01.01.2.01.01',
            'nama_sub_kegiatan' => 'Koordinasi Pemerintahan',
            'kode_rekening' => '5.1.02.04.01.0003',
            'nama_rekening' => 'Belanja Perjalanan Dinas Dalam Kota',
            'kategori_belanja' => 'B.4',
            'pagu_dpa' => 10000000,
        ]);

        $rekeningAtk = AnggaranRekening::create([
            'unit_kerja_id' => $unit->id,
            'tahun_anggaran' => 2026,
            'kode_sub_kegiatan' => '7.01.01.2.01.01',
            'nama_sub_kegiatan' => 'Koordinasi Pemerintahan',
            'kode_rekening' => '5.1.02.01.01.0024',
            'nama_rekening' => 'Belanja ATK',
            'kategori_belanja' => 'B.1',
            'pagu_dpa' => 10000000,
        ]);

        $nonAsn = Pegawai::create([
            'unit_kerja_id' => $unit->id,
            'status_kepegawaian' => 'NON_ASN',
            'nip' => null,
            'nama' => 'Teguh Rahayu',
            'jabatan' => 'Pelaksana',
            'is_active' => true,
        ]);

        return [$unit, $operator, $rekeningSppd, $rekeningAtk, $nonAsn];
    }

    public function test_converts_sppd_assignment_to_kuitansi_and_locks_mutation_after_submit(): void
    {
        [$unit, $operator, $rekeningSppd, , $nonAsn] = $this->seedEnvironment();

        $res = $this->actingAs($operator)
            ->postJson('/api/v1/sppd-assignments', [
                'nomor_surat_tugas' => '010/Tarkid/SPPD/X/2026',
                'maksud_perjalanan' => 'Koordinasi Sukakarya',
                'tempat_berangkat' => 'Kecamatan',
                'tempat_tujuan' => 'Kelurahan Sukakarya',
                'tanggal_berangkat' => '2026-10-19',
                'tanggal_kembali' => '2026-10-19',
                'peserta' => [
                    [
                        'pegawai_id' => $nonAsn->id,
                        'nomor_spd' => '010/SPD/X/2026',
                        'tingkat_biaya' => '70000',
                        'biaya_items' => [
                            ['uraian_biaya' => 'Uang Transpor Lokal', 'nominal' => 70000],
                        ],
                    ],
                ],
            ])
            ->assertCreated();

        $assignmentId = $res->json('data.id');

        $convertRes = $this->actingAs($operator)
            ->postJson("/api/v1/sppd-assignments/{$assignmentId}/convert-kuitansi", [
                'anggaran_rekening_id' => $rekeningSppd->id,
                'bulan_anggaran' => 10,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'SELESAI')
            ->assertJsonPath('data.kuitansi.nominal_bruto', '70000.00')
            ->assertJsonPath('data.kuitansi.golongan_asn', 'NON_ASN');

        $kuitansiId = $convertRes->json('data.kuitansi_id');
        $this->assertDatabaseHas('kuitansi_sppd_peserta', [
            'kuitansi_id' => $kuitansiId,
            'pegawai_id' => $nonAsn->id,
        ]);

        // Terlihat di SppdReportService
        $report = app(SppdReportService::class)->getPaginatedReport($operator);
        $this->assertSame(1, $report->total());

        // Kunci mutasi setelah Kuitansi diajukan (MENUNGGU_PPTK)
        Kuitansi::whereKey($kuitansiId)->update(['status' => 'MENUNGGU_PPTK']);

        $this->actingAs($operator)
            ->putJson("/api/v1/sppd-assignments/{$assignmentId}", [
                'maksud_perjalanan' => 'Ubah setelah submit',
                'tempat_berangkat' => 'Kecamatan',
                'tempat_tujuan' => 'Kelurahan Sukakarya',
                'tanggal_berangkat' => '2026-10-19',
                'tanggal_kembali' => '2026-10-19',
                'peserta' => [
                    ['pegawai_id' => $nonAsn->id],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'SPPD_UPDATE_REJECTED')
            ->assertJsonStructure(['error' => ['details' => ['kuitansi_id']]]);
    }

    public function test_link_existing_kuitansi_enforces_guards(): void
    {
        [$unit, $operator, $rekeningSppd, $rekeningAtk, $nonAsn] = $this->seedEnvironment();

        $assignment = SppdAssignment::create([
            'unit_kerja_id' => $unit->id,
            'user_id' => $operator->id,
            'maksud_perjalanan' => 'Monitoring',
            'tempat_berangkat' => 'Kecamatan',
            'tempat_tujuan' => 'Kelurahan Jayawaras',
            'tanggal_berangkat' => '2026-10-20',
            'tanggal_kembali' => '2026-10-20',
            'pemberi_perintah_nama' => 'Camat',
            'pemberi_perintah_jabatan' => 'Camat',
            'status' => 'TERBIT',
        ]);
        $assignment->peserta()->create(['pegawai_id' => $nonAsn->id, 'urutan' => 1]);

        $nonSppdKuitansi = Kuitansi::create([
            'nomor_kuitansi' => 'KW-ATK-001',
            'unit_kerja_id' => $unit->id,
            'anggaran_rekening_id' => $rekeningAtk->id,
            'user_id' => $operator->id,
            'bulan_anggaran' => 10,
            'tanggal_transaksi' => '2026-10-20',
            'uraian' => 'ATK',
            'nama_penerima' => 'Toko',
            'nominal_bruto' => 70000,
            'total_pajak' => 0,
            'nominal_neto' => 70000,
            'status' => 'DRAFT',
        ]);

        $this->actingAs($operator)
            ->postJson("/api/v1/sppd-assignments/{$assignment->id}/link-kuitansi", [
                'kuitansi_id' => $nonSppdKuitansi->id,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'SPPD_LINK_REJECTED')
            ->assertJsonStructure(['error' => ['details' => ['kuitansi_id']]]);

        $validKuitansi = Kuitansi::create([
            'nomor_kuitansi' => 'KW-SPPD-002',
            'unit_kerja_id' => $unit->id,
            'anggaran_rekening_id' => $rekeningSppd->id,
            'user_id' => $operator->id,
            'bulan_anggaran' => 10,
            'tanggal_transaksi' => '2026-10-20',
            'uraian' => 'Monitoring',
            'nama_penerima' => 'Teguh Rahayu',
            'nominal_bruto' => 70000,
            'total_pajak' => 0,
            'nominal_neto' => 70000,
            'status' => 'DRAFT',
        ]);

        $this->actingAs($operator)
            ->postJson("/api/v1/sppd-assignments/{$assignment->id}/link-kuitansi", [
                'kuitansi_id' => $validKuitansi->id,
            ])
            ->assertOk()
            ->assertJsonPath('data.kuitansi_id', $validKuitansi->id)
            ->assertJsonPath('data.status', 'SELESAI');
    }

    public function test_updating_linked_sppd_assignment_syncs_kuitansi_and_blocks_non_sppd_rekening_change(): void
    {
        [$unit, $operator, $rekeningSppd, $rekeningAtk, $pegawai] = $this->seedEnvironment();

        $created = $this->actingAs($operator)->postJson('/api/v1/sppd-assignments', [
            'maksud_perjalanan' => 'Koordinasi Awal',
            'tempat_berangkat' => 'Tarogong Kidul',
            'tempat_tujuan' => 'Bandung',
            'tanggal_berangkat' => '2026-11-02',
            'tanggal_kembali' => '2026-11-03',
            'peserta' => [
                [
                    'pegawai_id' => $pegawai->id,
                    'biaya_items' => [
                        ['uraian_biaya' => 'Uang Harian', 'nominal' => 100000],
                    ],
                ],
            ],
        ])->assertCreated();

        $assignmentId = $created->json('data.id');

        $converted = $this->actingAs($operator)
            ->postJson("/api/v1/sppd-assignments/{$assignmentId}/convert-kuitansi", [
                'anggaran_rekening_id' => $rekeningSppd->id,
                'bulan_anggaran' => 11,
            ])
            ->assertOk();

        $kuitansiId = $converted->json('data.kuitansi_id');

        $this->actingAs($operator)
            ->putJson("/api/v1/sppd-assignments/{$assignmentId}", [
                'maksud_perjalanan' => 'Koordinasi Revisi',
                'tempat_berangkat' => 'Tarogong Kidul',
                'tempat_tujuan' => 'Jakarta',
                'tanggal_berangkat' => '2026-11-05',
                'tanggal_kembali' => '2026-11-06',
                'peserta' => [
                    [
                        'pegawai_id' => $pegawai->id,
                        'biaya_items' => [
                            ['uraian_biaya' => 'Uang Harian', 'nominal' => 250000],
                        ],
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'SELESAI');

        $this->assertDatabaseHas('kuitansi', [
            'id' => $kuitansiId,
            'uraian' => 'Koordinasi Revisi',
            'nominal_bruto' => 250000,
        ]);

        $this->assertDatabaseHas('kuitansi_sppd_peserta', [
            'kuitansi_id' => $kuitansiId,
            'pegawai_id' => $pegawai->id,
            'tujuan' => 'Jakarta',
        ]);

        $this->actingAs($operator)
            ->putJson("/api/v1/receipts/{$kuitansiId}", [
                'anggaran_rekening_id' => $rekeningAtk->id,
                'bulan_anggaran' => 11,
                'tanggal_transaksi' => '2026-11-06',
                'uraian' => 'Coba pindah ke non-SPPD',
                'nama_penerima' => 'Teguh Rahayu',
                'items' => [
                    ['nama_barang' => 'ATK', 'volume' => 1, 'satuan' => 'Paket', 'harga_satuan' => 250000],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['anggaran_rekening_id']]]);

        // 1. Update penugasan SPPD tertaut dengan biaya_items kosong atau rekening null ditolak 422
        $this->actingAs($operator)
            ->putJson("/api/v1/sppd-assignments/{$assignmentId}", [
                'anggaran_rekening_id' => null,
                'maksud_perjalanan' => 'Koordinasi Revisi',
                'tempat_berangkat' => 'Tarogong Kidul',
                'tempat_tujuan' => 'Jakarta',
                'tanggal_berangkat' => '2026-11-05',
                'tanggal_kembali' => '2026-11-06',
                'peserta' => [
                    [
                        'pegawai_id' => $pegawai->id,
                        'biaya_items' => [
                            ['jenis_biaya' => 'UANG_HARIAN', 'uraian_biaya' => 'Uang Harian', 'nominal' => 250000],
                        ],
                    ],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['anggaran_rekening_id']]]);

        $this->actingAs($operator)
            ->putJson("/api/v1/sppd-assignments/{$assignmentId}", [
                'anggaran_rekening_id' => $rekeningSppd->id,
                'maksud_perjalanan' => 'Koordinasi Revisi',
                'tempat_berangkat' => 'Tarogong Kidul',
                'tempat_tujuan' => 'Jakarta',
                'tanggal_berangkat' => '2026-11-05',
                'tanggal_kembali' => '2026-11-06',
                'peserta' => [
                    [
                        'pegawai_id' => $pegawai->id,
                        'biaya_items' => [],
                    ],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['peserta']]]);

        // 2. Edit nominal langsung via PUT /api/v1/receipts/{id} pada kuitansi tertaut ditolak 422
        $this->actingAs($operator)
            ->putJson("/api/v1/receipts/{$kuitansiId}", [
                'anggaran_rekening_id' => $rekeningSppd->id,
                'bulan_anggaran' => 11,
                'tanggal_transaksi' => '2026-11-06',
                'uraian' => 'Ubah nominal langsung',
                'nama_penerima' => 'Teguh Rahayu',
                'items' => [
                    ['nama_barang' => 'Uang Harian', 'volume' => 1, 'satuan' => 'OH', 'harga_satuan' => 999000],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['details' => ['items']]]);
    }
}
