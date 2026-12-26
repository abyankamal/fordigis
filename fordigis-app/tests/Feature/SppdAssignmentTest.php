<?php

namespace Tests\Feature;

use App\Models\AnggaranRekening;
use App\Models\Kuitansi;
use App\Models\Pegawai;
use App\Models\PptkSubkegiatanAssignment;
use App\Models\SppdAssignment;
use App\Models\SppdPeserta;
use App\Models\UnitKerja;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SppdAssignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_can_crud_sppd_assignment_with_mixed_asn_and_non_asn(): void
    {
        $kecamatan = UnitKerja::create([
            'kode_unit' => '7.01.0.00.0.00.41.0000',
            'nama_unit' => 'Kecamatan Tarogong Kidul',
            'tipe' => 'KECAMATAN',
            'pejabat_nama' => 'AHMAD MAWARDI,AP,.SE',
            'pejabat_nip' => '197005101990091001',
            'pejabat_jabatan' => 'Camat Tarogong Kidul',
            'is_active' => true,
        ]);

        $operator = User::factory()->create([
            'role' => 'BP',
            'unit_kerja_id' => $kecamatan->id,
        ]);

        $asn = Pegawai::create([
            'unit_kerja_id' => $kecamatan->id,
            'status_kepegawaian' => 'ASN',
            'nip' => '198211032010012002',
            'nama' => 'Siti Supiah,S.Ip',
            'jabatan' => 'Kasubbag Umum & Evlap',
            'golongan' => 'Penata III/c',
            'is_active' => true,
        ]);

        $nonAsn = Pegawai::create([
            'unit_kerja_id' => $kecamatan->id,
            'status_kepegawaian' => 'NON_ASN',
            'nip' => null,
            'nama' => 'Teguh Rahayu',
            'jabatan' => 'Pelaksana',
            'is_active' => true,
        ]);

        $createRes = $this->actingAs($operator)
            ->postJson('/api/v1/sppd-assignments', [
                'nomor_surat_tugas' => '001/Tarkid/SPPD/X/2026',
                'maksud_perjalanan' => 'Koordinasi Kelurahan',
                'tempat_berangkat' => 'Kecamatan',
                'tempat_tujuan' => 'Kelurahan Sukakarya',
                'tanggal_berangkat' => '2026-10-19',
                'tanggal_kembali' => '2026-10-19',
                'status' => 'TERBIT',
                'peserta' => [
                    [
                        'pegawai_id' => $asn->id,
                        'nomor_spd' => '001/SPD/X/2026',
                        'tingkat_biaya' => '370000',
                        'biaya_items' => [
                            ['uraian_biaya' => 'Uang Transpor Lokal', 'nominal' => 370000],
                        ],
                    ],
                    [
                        'pegawai_id' => $nonAsn->id,
                        'nomor_spd' => '002/SPD/X/2026',
                        'tingkat_biaya' => '70000',
                        'biaya_items' => [
                            ['uraian_biaya' => 'Uang Transpor Lokal', 'nominal' => 70000],
                        ],
                    ],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.pemberi_perintah_nama', 'AHMAD MAWARDI,AP,.SE')
            ->assertJsonCount(2, 'data.peserta');

        $id = $createRes->json('data.id');

        $this->actingAs($operator)
            ->putJson("/api/v1/sppd-assignments/{$id}", [
                'maksud_perjalanan' => 'Koordinasi Kelurahan (Revisi)',
                'tempat_berangkat' => 'Kecamatan',
                'tempat_tujuan' => 'Kelurahan Sukakarya',
                'tanggal_berangkat' => '2026-10-19',
                'tanggal_kembali' => '2026-10-19',
                'peserta' => [
                    ['pegawai_id' => $nonAsn->id, 'nomor_spd' => '002/SPD/X/2026'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.maksud_perjalanan', 'Koordinasi Kelurahan (Revisi)')
            ->assertJsonCount(1, 'data.peserta');

        $this->actingAs($operator)
            ->deleteJson("/api/v1/sppd-assignments/{$id}")
            ->assertOk();
    }

    public function test_enforces_unit_kerja_isolation_and_read_only_role_restrictions(): void
    {
        $kelA = UnitKerja::create([
            'kode_unit' => '7.01.0.00.0.00.41.0001',
            'nama_unit' => 'Kelurahan Pataruman',
            'tipe' => 'KELURAHAN',
            'pejabat_nama' => 'Lurah A',
            'pejabat_jabatan' => 'Lurah Pataruman',
            'is_active' => true,
        ]);

        $kelB = UnitKerja::create([
            'kode_unit' => '7.01.0.00.0.00.41.0006',
            'nama_unit' => 'Kelurahan Jayawaras',
            'tipe' => 'KELURAHAN',
            'pejabat_nama' => 'Lurah B',
            'pejabat_jabatan' => 'Lurah Jayawaras',
            'is_active' => true,
        ]);

        $bppA = User::factory()->create(['role' => 'BPP', 'unit_kerja_id' => $kelA->id]);
        $bppB = User::factory()->create(['role' => 'BPP', 'unit_kerja_id' => $kelB->id]);
        $lurahA = User::factory()->create(['role' => 'LURAH', 'unit_kerja_id' => $kelA->id]);

        $pegawaiA = Pegawai::create([
            'unit_kerja_id' => $kelA->id,
            'status_kepegawaian' => 'ASN',
            'nip' => '196612111986032003',
            'nama' => 'Lina Maryati',
            'is_active' => true,
        ]);

        $res = $this->actingAs($bppA)
            ->postJson('/api/v1/sppd-assignments', [
                'maksud_perjalanan' => 'Rapat PBB',
                'tempat_berangkat' => 'Jayawaras',
                'tempat_tujuan' => 'Kecamatan',
                'tanggal_berangkat' => '2026-10-22',
                'tanggal_kembali' => '2026-10-22',
                'peserta' => [['pegawai_id' => $pegawaiA->id]],
            ])
            ->assertCreated();

        $id = $res->json('data.id');

        $this->actingAs($bppB)->getJson("/api/v1/sppd-assignments/{$id}")->assertForbidden();
        $this->actingAs($bppB)->deleteJson("/api/v1/sppd-assignments/{$id}")->assertForbidden();

        $this->actingAs($lurahA)->postJson('/api/v1/sppd-assignments', [
            'maksud_perjalanan' => 'Test',
            'tempat_berangkat' => 'A',
            'tempat_tujuan' => 'B',
            'tanggal_berangkat' => '2026-10-23',
            'tanggal_kembali' => '2026-10-23',
            'peserta' => [['pegawai_id' => $pegawaiA->id]],
        ])->assertForbidden();
    }

    public function test_readonly_roles_bp_cross_unit_and_link_kuitansi_guards(): void
    {
        $kecamatan = UnitKerja::create([
            'kode_unit' => '7.01.0.00.0.00.41.0000',
            'nama_unit' => 'Kecamatan Tarogong Kidul',
            'tipe' => 'KECAMATAN',
            'is_active' => true,
        ]);

        $kelA = UnitKerja::create([
            'kode_unit' => '7.01.0.00.0.00.41.1001',
            'nama_unit' => 'Kelurahan Pataruman',
            'tipe' => 'KELURAHAN',
            'is_active' => true,
        ]);

        $kelB = UnitKerja::create([
            'kode_unit' => '7.01.0.00.0.00.41.1002',
            'nama_unit' => 'Kelurahan Jayawaras',
            'tipe' => 'KELURAHAN',
            'is_active' => true,
        ]);

        $bppA = User::factory()->create(['role' => 'BPP', 'unit_kerja_id' => $kelA->id]);
        $bpKec = User::factory()->create(['role' => 'BP', 'unit_kerja_id' => $kecamatan->id]);
        $sekmat = User::factory()->create(['role' => 'SEKMAT', 'unit_kerja_id' => $kecamatan->id]);
        $kpa = User::factory()->create(['role' => 'KPA', 'unit_kerja_id' => $kecamatan->id]);
        $lurahA = User::factory()->create(['role' => 'LURAH', 'unit_kerja_id' => $kelA->id]);

        $pegawaiA = Pegawai::create([
            'unit_kerja_id' => $kelA->id,
            'status_kepegawaian' => 'NON_ASN',
            'nip' => null,
            'nama' => 'Pegawai A',
            'is_active' => true,
        ]);

        $rekKelB = AnggaranRekening::create([
            'unit_kerja_id' => $kelB->id,
            'kode_sub_kegiatan' => '7.01.03.2.02.0001',
            'nama_sub_kegiatan' => 'Sub Kel B',
            'kode_rekening' => '5.1.02.04.01.0003',
            'nama_rekening' => 'Belanja Perjadin Kel B',
            'pagu_murni' => 10000000,
            'pagu_perubahan' => 10000000,
            'kategori_belanja' => 'B.4',
            'is_leaf' => true,
        ]);

        $kuitansiKelB = Kuitansi::create([
            'nomor_kuitansi' => 'KW-KELB-001',
            'unit_kerja_id' => $kelB->id,
            'anggaran_rekening_id' => $rekKelB->id,
            'user_id' => $bppA->id,
            'bulan_anggaran' => 10,
            'tanggal_transaksi' => '2026-10-20',
            'uraian' => 'Perjadin Kel B',
            'nama_penerima' => 'Pegawai Kel B',
            'nominal_bruto' => 100000,
            'total_pajak' => 0,
            'nominal_neto' => 100000,
            'status' => 'DRAFT',
        ]);

        $createRes = $this->actingAs($bppA)
            ->postJson('/api/v1/sppd-assignments', [
                'maksud_perjalanan' => 'Koordinasi',
                'tempat_berangkat' => 'Pataruman',
                'tempat_tujuan' => 'Kecamatan',
                'tanggal_berangkat' => '2026-10-20',
                'tanggal_kembali' => '2026-10-20',
                'peserta' => [['pegawai_id' => $pegawaiA->id]],
            ])
            ->assertCreated();

        $id = $createRes->json('data.id');

        // 1. KPA dan LURAH mendapat 403 di create/edit web & semua mutasi API SPPD
        foreach ([$kpa, $lurahA] as $readOnlyUser) {
            $this->actingAs($readOnlyUser)->get('/sppd-assignments/create')->assertForbidden();
            $this->actingAs($readOnlyUser)->get("/sppd-assignments/{$id}/edit")->assertForbidden();
            $this->actingAs($readOnlyUser)->postJson('/api/v1/sppd-assignments', [
                'maksud_perjalanan' => 'Test',
                'tempat_berangkat' => 'A',
                'tempat_tujuan' => 'B',
                'tanggal_berangkat' => '2026-10-25',
                'tanggal_kembali' => '2026-10-25',
                'peserta' => [['pegawai_id' => $pegawaiA->id]],
            ])->assertForbidden();
            $this->actingAs($readOnlyUser)->putJson("/api/v1/sppd-assignments/{$id}", [
                'maksud_perjalanan' => 'Ubah',
                'tempat_berangkat' => 'A',
                'tempat_tujuan' => 'B',
                'tanggal_berangkat' => '2026-10-20',
                'tanggal_kembali' => '2026-10-20',
                'peserta' => [['pegawai_id' => $pegawaiA->id]],
            ])->assertForbidden();
            $this->actingAs($readOnlyUser)->deleteJson("/api/v1/sppd-assignments/{$id}")->assertForbidden();
            $this->actingAs($readOnlyUser)->postJson("/api/v1/sppd-assignments/{$id}/convert-kuitansi", [
                'anggaran_rekening_id' => $rekKelB->id,
                'bulan_anggaran' => 10,
            ])->assertForbidden();
            $this->actingAs($readOnlyUser)->postJson("/api/v1/sppd-assignments/{$id}/link-kuitansi", [
                'kuitansi_id' => $kuitansiKelB->id,
            ])->assertForbidden();
        }

        // 2. BP Kecamatan ditolak 403 saat mencoba memutasi SppdAssignment milik Kelurahan
        $this->actingAs($bpKec)->putJson("/api/v1/sppd-assignments/{$id}", [
            'maksud_perjalanan' => 'Ubah oleh BP',
            'tempat_berangkat' => 'A',
            'tempat_tujuan' => 'B',
            'tanggal_berangkat' => '2026-10-20',
            'tanggal_kembali' => '2026-10-20',
            'peserta' => [['pegawai_id' => $pegawaiA->id]],
        ])->assertForbidden();
        $this->actingAs($bpKec)->deleteJson("/api/v1/sppd-assignments/{$id}")->assertForbidden();

        // 3. linkKuitansi menolak 403 jika kuitansi berada di luar scope canMutateReceipt()
        $this->actingAs($bppA)
            ->postJson("/api/v1/sppd-assignments/{$id}/link-kuitansi", [
                'kuitansi_id' => $kuitansiKelB->id,
            ])
            ->assertForbidden();

        // 4. BP Kecamatan ditolak 403 saat membuat SPPD atas nama Kelurahan lain
        $this->actingAs($bpKec)->postJson('/api/v1/sppd-assignments', [
            'unit_kerja_id' => $kelA->id,
            'maksud_perjalanan' => 'SPPD Lintas Unit oleh BP',
            'tempat_berangkat' => 'Tarogong Kidul',
            'tempat_tujuan' => 'Bandung',
            'tanggal_berangkat' => '2026-10-26',
            'tanggal_kembali' => '2026-10-26',
            'peserta' => [['pegawai_id' => $pegawaiA->id]],
        ])->assertForbidden();

        // 5. KPA, SEKMAT, dan BP berwenang melihat detail SPPD Kelurahan (API & Web)
        foreach ([$kpa, $sekmat, $bpKec] as $skpdReader) {
            $this->actingAs($skpdReader)->getJson("/api/v1/sppd-assignments/{$id}")->assertOk();
            $this->actingAs($skpdReader)->get("/sppd-assignments/{$id}")->assertOk();
        }

        // 6. Role read-only ditolak 403 pada check-conflicts
        $this->actingAs($lurahA)->postJson('/api/v1/sppd-assignments/check-conflicts', [
            'tanggal_berangkat' => '2026-10-01',
            'tanggal_kembali' => '2026-10-31',
            'peserta' => [['pegawai_id' => $pegawaiA->id]],
        ])->assertForbidden();
    }

    public function test_pptk_subkegiatan_scoping_blocks_cross_subkegiatan_sppd_read_edit_and_pdf(): void
    {
        $kecamatan = UnitKerja::create([
            'kode_unit' => '7.01.0.00.0.00.41.0000',
            'nama_unit' => 'Kecamatan Tarogong Kidul',
            'tipe' => 'KECAMATAN',
            'is_active' => true,
        ]);
        $kelurahan = UnitKerja::create([
            'kode_unit' => '7.01.0.00.0.00.41.0001',
            'nama_unit' => 'Kelurahan Sukagalih',
            'tipe' => 'KELURAHAN',
            'is_active' => true,
        ]);

        $operator = User::factory()->create([
            'unit_kerja_id' => $kecamatan->id,
            'role' => 'BP',
        ]);

        $rekA = AnggaranRekening::create([
            'unit_kerja_id' => $kecamatan->id,
            'kode_sub_kegiatan' => '7.01.01.2.01.0001',
            'nama_sub_kegiatan' => 'Sub Kegiatan A',
            'kode_rekening' => '5.1.02.04.01.0001',
            'nama_rekening' => 'Belanja Perjadin Biasa',
            'pagu_murni' => 20000000,
            'pagu_perubahan' => 20000000,
            'kategori_belanja' => 'B.4',
            'is_leaf' => true,
        ]);

        $rekB = AnggaranRekening::create([
            'unit_kerja_id' => $kecamatan->id,
            'kode_sub_kegiatan' => '7.01.01.2.01.0099',
            'nama_sub_kegiatan' => 'Sub Kegiatan Lain',
            'kode_rekening' => '5.1.02.04.01.0001',
            'nama_rekening' => 'Belanja Perjadin Biasa',
            'pagu_murni' => 20000000,
            'pagu_perubahan' => 20000000,
            'kategori_belanja' => 'B.4',
            'is_leaf' => true,
        ]);

        $pptkKec = User::factory()->create([
            'unit_kerja_id' => $kecamatan->id,
            'role' => 'PPTK_KEC',
        ]);
        $pptkKec->assignRole('PPTK_KEC');
        PptkSubkegiatanAssignment::create([
            'user_id' => $pptkKec->id,
            'unit_kerja_id' => $kecamatan->id,
            'kode_sub_kegiatan' => $rekA->kode_sub_kegiatan,
        ]);

        $pptkKel = User::factory()->create([
            'unit_kerja_id' => $kelurahan->id,
            'role' => 'PPTK_KEL',
        ]);
        $pptkKel->assignRole('PPTK_KEL');

        $pegawai = Pegawai::create([
            'unit_kerja_id' => $kecamatan->id,
            'nama' => 'Pegawai Sub B',
            'nip' => '199101012020121001',
            'jabatan' => 'Staf',
            'golongan' => 'III/a',
            'is_active' => true,
        ]);

        $assignmentB = SppdAssignment::create([
            'unit_kerja_id' => $kecamatan->id,
            'user_id' => $operator->id,
            'anggaran_rekening_id' => $rekB->id,
            'nomor_surat_tugas' => 'ST-SUB-B-001',
            'maksud_perjalanan' => 'Perjalanan Sub B',
            'tempat_berangkat' => 'Garut',
            'tempat_tujuan' => 'Bandung',
            'tanggal_berangkat' => '2026-11-01',
            'tanggal_kembali' => '2026-11-02',
            'pemberi_perintah_nama' => 'Camat Tarogong Kidul',
            'pemberi_perintah_jabatan' => 'Camat',
            'status' => 'DRAFT',
        ]);
        SppdPeserta::create([
            'sppd_assignment_id' => $assignmentB->id,
            'pegawai_id' => $pegawai->id,
            'urutan' => 1,
        ]);

        // List API tidak menampilkan penugasan Sub B ke PPTK yang hanya ditugaskan di Sub A
        $listRes = $this->actingAs($pptkKec)->getJson('/api/v1/sppd-assignments')->assertOk();
        $ids = collect($listRes->json('data.data'))->pluck('id')->all();
        $this->assertNotContains($assignmentB->id, $ids);

        // API show, Web show, Web edit, dan PDF ditolak 403
        $this->actingAs($pptkKec)->getJson("/api/v1/sppd-assignments/{$assignmentB->id}")->assertForbidden();
        $this->actingAs($pptkKec)->get("/sppd-assignments/{$assignmentB->id}")->assertForbidden();
        $this->actingAs($pptkKec)->get("/sppd-assignments/{$assignmentB->id}/edit")->assertForbidden();
        $this->actingAs($pptkKec)->get("/sppd-assignments/{$assignmentB->id}/pdf")->assertForbidden();

        // PPTK_KEL ditolak 403 di halaman create SPPD
        $this->actingAs($pptkKel)->get('/sppd-assignments/create')->assertForbidden();
    }

    public function test_rejects_sppd_assignment_nominal_overflow_precision_and_aggregate_limit(): void
    {
        $kecamatan = UnitKerja::create([
            'kode_unit' => '7.01.0.00.0.00.41.0000',
            'nama_unit' => 'Kecamatan Tarogong Kidul',
            'tipe' => 'KECAMATAN',
            'is_active' => true,
        ]);

        $operator = User::factory()->create([
            'role' => 'BP',
            'unit_kerja_id' => $kecamatan->id,
        ]);

        $pegawai = Pegawai::create([
            'unit_kerja_id' => $kecamatan->id,
            'status_kepegawaian' => 'ASN',
            'nip' => '198501012010011009',
            'nama' => 'Uji Batas Nominal',
            'is_active' => true,
        ]);

        $basePayload = [
            'maksud_perjalanan' => 'Uji Validasi Nominal',
            'tempat_berangkat' => 'Kecamatan',
            'tempat_tujuan' => 'Garut Kota',
            'tanggal_berangkat' => '2026-10-20',
            'tanggal_kembali' => '2026-10-20',
        ];

        // 1. dibayar_semula melebihi DECIMAL(15,2)
        $this->actingAs($operator)->postJson('/api/v1/sppd-assignments', [
            ...$basePayload,
            'peserta' => [[
                'pegawai_id' => $pegawai->id,
                'dibayar_semula' => '10000000000000.00',
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['peserta.0.dibayar_semula']);

        // 2. biaya_items nominal melebihi DECIMAL(15,2)
        $this->actingAs($operator)->postJson('/api/v1/sppd-assignments', [
            ...$basePayload,
            'peserta' => [[
                'pegawai_id' => $pegawai->id,
                'biaya_items' => [
                    ['uraian_biaya' => 'Transpor', 'nominal' => '10000000000000.00'],
                ],
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['peserta.0.biaya_items.0.nominal']);

        // 3. biaya_items nominal melebihi 2 angka desimal
        $this->actingAs($operator)->postJson('/api/v1/sppd-assignments', [
            ...$basePayload,
            'peserta' => [[
                'pegawai_id' => $pegawai->id,
                'biaya_items' => [
                    ['uraian_biaya' => 'Transpor', 'nominal' => '1000.123'],
                ],
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['peserta.0.biaya_items.0.nominal']);

        // 4. Total agregat lintas biaya_items melebihi DECIMAL(15,2)
        $this->actingAs($operator)->postJson('/api/v1/sppd-assignments', [
            ...$basePayload,
            'peserta' => [[
                'pegawai_id' => $pegawai->id,
                'biaya_items' => [
                    ['uraian_biaya' => 'Biaya 1', 'nominal' => '6000000000000.00'],
                    ['uraian_biaya' => 'Biaya 2', 'nominal' => '5000000000000.00'],
                ],
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['peserta']);
    }
}
