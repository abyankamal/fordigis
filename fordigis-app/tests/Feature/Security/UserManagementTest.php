<?php

namespace Tests\Feature\Security;

use App\Models\AnggaranRekening;
use App\Models\Kuitansi;
use App\Models\KuitansiPajak;
use App\Models\MasterDokumenBundel;
use App\Models\PengajuanSpj;
use App\Models\PengajuanSpjDokumen;
use App\Models\PengaturanKepatuhan;
use App\Models\PptkSubkegiatanAssignment;
use App\Models\SppdAssignment;
use App\Models\UnitKerja;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    protected User $adminUser;

    protected User $operatorUser;

    protected UnitKerja $kecamatan;

    protected UnitKerja $pataruman;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(DatabaseSeeder::class);

        $this->kecamatan = UnitKerja::where('tipe', 'KECAMATAN')->firstOrFail();
        $this->pataruman = UnitKerja::where('nama_unit', 'Kelurahan Pataruman')->firstOrFail();

        $this->adminUser = User::where('username', 'kasubag.keuangan')->firstOrFail();
        $this->operatorUser = User::where('username', 'bp')->firstOrFail();
    }

    public function test_unauthorized_user_cannot_access_user_management_api(): void
    {
        $response = $this->actingAs($this->operatorUser)
            ->getJson('/api/v1/users');

        $response->assertStatus(403);
    }

    public function test_authorized_admin_can_list_users_with_filters(): void
    {
        $response = $this->actingAs($this->adminUser)
            ->getJson('/api/v1/users?unit_kerja_id='.$this->pataruman->id);

        $response->assertOk()
            ->assertJsonPath('success', true);

        $data = $response->json('data');
        $this->assertNotEmpty($data);

        foreach ($data as $item) {
            $this->assertEquals($this->pataruman->id, $item['unit_kerja_id']);
        }
    }

    public function test_admin_can_create_new_lurah_user(): void
    {
        $payload = [
            'name' => 'Lurah Jayawaras Baru',
            'username' => 'lurah.jayawaras.baru',
            'email' => null,
            'password' => 'password123',
            'role' => 'LURAH',
            'unit_kerja_id' => $this->pataruman->id,
            'nip' => '198001012005011005',
            'jabatan' => 'Lurah / KPA',
        ];

        $response = $this->actingAs($this->adminUser)
            ->postJson('/api/v1/users', $payload);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'Lurah Jayawaras Baru')
            ->assertJsonPath('data.username', 'lurah.jayawaras.baru')
            ->assertJsonPath('data.role', 'LURAH');

        $this->assertDatabaseHas('users', [
            'username' => 'lurah.jayawaras.baru',
            'email' => null,
            'role' => 'LURAH',
        ]);
    }

    public function test_admin_can_create_pptk_user_with_subkegiatan_assignments(): void
    {
        $payload = [
            'name' => 'PPTK Baru Pataruman',
            'username' => 'pptk.baru.pataruman',
            'email' => 'pptk.baru.pataruman@tarkid.garutkab.go.id',
            'password' => 'password123',
            'role' => 'PPTK_KEL',
            'unit_kerja_id' => $this->pataruman->id,
            'nip' => '198502022009011002',
            'jabatan' => 'Kasi Ekbang',
            'sub_kegiatan_codes' => ['7.01.03.2.02.0002'],
        ];

        $response = $this->actingAs($this->adminUser)
            ->postJson('/api/v1/users', $payload);

        $response->assertStatus(201)
            ->assertJsonPath('success', true);

        $createdUserId = $response->json('data.id');

        $this->assertDatabaseHas('pptk_subkegiatan_assignments', [
            'user_id' => $createdUserId,
            'kode_sub_kegiatan' => '7.01.03.2.02.0002',
            'unit_kerja_id' => $this->pataruman->id,
        ]);
    }

    public function test_admin_can_update_user_and_reassign_subkegiatan(): void
    {
        $pptk = User::where('username', 'pptk.sarpras.pataruman')->firstOrFail();

        $payload = [
            'name' => 'PPTK Sarpras Pataruman Diperbarui',
            'username' => $pptk->username,
            'email' => $pptk->email,
            'role' => 'PPTK_KEL',
            'unit_kerja_id' => $this->pataruman->id,
            'nip' => '198000000000000000',
            'jabatan' => 'Kasi Pembangunan',
            'sub_kegiatan_codes' => ['7.01.03.2.02.0002', '7.01.03.2.02.0003'],
        ];

        $response = $this->actingAs($this->adminUser)
            ->putJson('/api/v1/users/'.$pptk->id, $payload);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'PPTK Sarpras Pataruman Diperbarui');

        $assignments = PptkSubkegiatanAssignment::where('user_id', $pptk->id)->pluck('kode_sub_kegiatan')->toArray();
        $this->assertEqualsCanonicalizing(['7.01.03.2.02.0002', '7.01.03.2.02.0003'], $assignments);
    }

    public function test_user_cannot_delete_self(): void
    {
        $response = $this->actingAs($this->adminUser)
            ->deleteJson('/api/v1/users/'.$this->adminUser->id);

        $response->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_admin_can_delete_user_without_receipts(): void
    {
        $newUser = User::create([
            'name' => 'Staf Magang',
            'email' => 'magang@tarkid.garutkab.go.id',
            'password' => bcrypt('password'),
            'role' => 'BP',
            'unit_kerja_id' => $this->pataruman->id,
        ]);

        $response = $this->actingAs($this->adminUser)
            ->deleteJson('/api/v1/users/'.$newUser->id);

        $response->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('users', [
            'id' => $newUser->id,
        ]);
    }

    public function test_kelurahan_scoped_user_is_forbidden_from_users_web_and_api(): void
    {
        $kelurahanAdmin = User::factory()->create([
            'unit_kerja_id' => $this->pataruman->id,
            'role' => 'VERIFIKATOR',
        ]);

        $this->actingAs($kelurahanAdmin)->get('/users')->assertStatus(403);
        $this->actingAs($kelurahanAdmin)->getJson('/api/v1/users')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');
        $this->actingAs($kelurahanAdmin)->getJson('/api/v1/users/sub-activities-options')->assertStatus(403);
        $this->actingAs($kelurahanAdmin)->postJson('/api/v1/users', [
            'name' => 'Test',
            'email' => 'blocked@tarkid.garutkab.go.id',
            'password' => 'password123',
            'role' => 'BP',
            'unit_kerja_id' => $this->pataruman->id,
        ])->assertStatus(403);
        $this->actingAs($kelurahanAdmin)->putJson('/api/v1/users/'.$this->operatorUser->id, [
            'name' => 'Test',
            'email' => $this->operatorUser->email,
            'role' => 'BP',
            'unit_kerja_id' => $this->pataruman->id,
        ])->assertStatus(403);
        $this->actingAs($kelurahanAdmin)->deleteJson('/api/v1/users/'.$this->operatorUser->id)->assertStatus(403);
    }

    public function test_role_unit_compatibility_and_active_unit_validation(): void
    {
        $inactiveUnit = UnitKerja::create([
            'kode_unit' => '7.01.0.00.0.00.41.9998',
            'nama_unit' => 'Unit Nonaktif',
            'tipe' => 'KELURAHAN',
            'is_active' => false,
        ]);

        // Inactive unit ditolak 422
        $this->actingAs($this->adminUser)->postJson('/api/v1/users', [
            'name' => 'User Nonaktif',
            'username' => 'user.nonaktif',
            'email' => 'inactive@tarkid.garutkab.go.id',
            'password' => 'password123',
            'role' => 'BP',
            'unit_kerja_id' => $inactiveUnit->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['unit_kerja_id']);

        // VERIFIKATOR/KPA/SEKMAT di KELURAHAN ditolak 422
        foreach (['VERIFIKATOR', 'KPA', 'SEKMAT'] as $skpdRole) {
            $this->actingAs($this->adminUser)->postJson('/api/v1/users', [
                'name' => "Salah {$skpdRole}",
                'username' => 'salah.'.strtolower($skpdRole),
                'email' => strtolower($skpdRole).'.kel@tarkid.garutkab.go.id',
                'password' => 'password123',
                'role' => $skpdRole,
                'unit_kerja_id' => $this->pataruman->id,
            ])->assertStatus(422)->assertJsonValidationErrors(['role']);
        }

        // SEKMAT di KECAMATAN diterima 201
        $this->actingAs($this->adminUser)->postJson('/api/v1/users', [
            'name' => 'Sekmat Baru',
            'username' => 'sekmat.baru',
            'email' => null,
            'password' => 'password123',
            'role' => 'SEKMAT',
            'unit_kerja_id' => $this->kecamatan->id,
        ])->assertCreated()->assertJsonPath('data.role', 'SEKMAT');

        // LURAH di KECAMATAN ditolak 422
        $this->actingAs($this->adminUser)->postJson('/api/v1/users', [
            'name' => 'Lurah Salah Unit',
            'username' => 'lurah.salah.unit',
            'email' => 'lurah.kec@tarkid.garutkab.go.id',
            'password' => 'password123',
            'role' => 'LURAH',
            'unit_kerja_id' => $this->kecamatan->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['role']);

        // Update ke kombinasi tidak valid juga ditolak 422
        $this->actingAs($this->adminUser)->putJson('/api/v1/users/'.$this->operatorUser->id, [
            'name' => $this->operatorUser->name,
            'username' => $this->operatorUser->username,
            'email' => $this->operatorUser->email,
            'role' => 'LURAH',
            'unit_kerja_id' => $this->kecamatan->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['role']);
    }

    public function test_skpd_admin_can_update_unit_profile_while_non_admin_is_forbidden(): void
    {
        $this->actingAs($this->adminUser)
            ->getJson('/api/v1/users/units-profile')
            ->assertOk();

        $this->actingAs($this->adminUser)
            ->putJson('/api/v1/users/units-profile/'.$this->pataruman->id, [
                'pejabat_nama' => 'H. Ahmad, S.Sos',
                'pejabat_nip' => '197501012000011001',
                'pejabat_jabatan' => 'Lurah Pataruman',
                'bendahara_nama' => 'Siti Aminah, S.E.',
                'bendahara_nip' => '198502022010012002',
                'kop_alamat' => 'Jl. Terusan Pembangunan No. 1',
                'kop_kode_pos' => '44151',
            ])
            ->assertOk()
            ->assertJsonPath('data.pejabat_nama', 'H. Ahmad, S.Sos')
            ->assertJsonPath('data.bendahara_nama', 'Siti Aminah, S.E.');

        $this->actingAs($this->operatorUser)
            ->putJson('/api/v1/users/units-profile/'.$this->pataruman->id, [
                'pejabat_nama' => 'Bypass',
            ])
            ->assertForbidden();
    }

    public function test_admin_cannot_self_demote_or_delete_user_with_sppd_assignments(): void
    {
        $this->actingAs($this->adminUser)
            ->putJson('/api/v1/users/'.$this->adminUser->id, [
                'name' => $this->adminUser->name,
                'username' => $this->adminUser->username,
                'email' => $this->adminUser->email,
                'role' => 'BPP',
                'unit_kerja_id' => $this->pataruman->id,
            ])
            ->assertStatus(422);

        $sppdCreator = User::factory()->create([
            'role' => 'BPP',
            'unit_kerja_id' => $this->pataruman->id,
        ]);

        SppdAssignment::create([
            'unit_kerja_id' => $this->pataruman->id,
            'user_id' => $sppdCreator->id,
            'maksud_perjalanan' => 'Koordinasi',
            'tempat_berangkat' => 'Pataruman',
            'tempat_tujuan' => 'Garut',
            'tanggal_berangkat' => '2026-10-01',
            'tanggal_kembali' => '2026-10-01',
            'pemberi_perintah_nama' => 'Camat',
            'pemberi_perintah_jabatan' => 'Camat Tarogong Kidul',
            'status' => 'DRAFT',
        ]);

        $this->actingAs($this->adminUser)
            ->deleteJson('/api/v1/users/'.$sppdCreator->id)
            ->assertStatus(422);
    }

    public function test_admin_cannot_delete_user_who_uploaded_bundle_doc_or_updated_tax_ntpn(): void
    {
        $docUploader = User::factory()->create([
            'role' => 'BPP',
            'unit_kerja_id' => $this->pataruman->id,
        ]);

        $bundle = PengajuanSpj::create([
            'nomor_bundel' => 'BND-LPJ_BPP/2026/05/0099',
            'unit_kerja_id' => $this->pataruman->id,
            'user_id' => $this->operatorUser->id,
            'jenis_bundel' => 'LPJ_BPP',
            'tahun_anggaran' => 2026,
            'bulan_periode' => 5,
            'total_bruto' => 0,
            'total_pajak' => 0,
            'total_neto' => 0,
            'status_bundel' => 'DRAFT',
        ]);

        PengajuanSpjDokumen::create([
            'pengajuan_spj_id' => $bundle->id,
            'kode_dokumen' => 'A_01',
            'nama_dokumen' => 'Nota Pencairan Dana (NPD)',
            'file_path' => 'bundles/2026/npd.pdf',
            'file_name' => 'npd.pdf',
            'file_size' => 1024,
            'mime_type' => 'application/pdf',
            'uploaded_by' => $docUploader->id,
        ]);

        $this->actingAs($this->adminUser)
            ->deleteJson('/api/v1/users/'.$docUploader->id)
            ->assertStatus(422);

        $ntpnUpdater = User::factory()->create([
            'role' => 'BPP',
            'unit_kerja_id' => $this->pataruman->id,
        ]);

        $rekening = AnggaranRekening::create([
            'unit_kerja_id' => $this->pataruman->id,
            'kode_sub_kegiatan' => '7.01.03.2.02.0001',
            'nama_sub_kegiatan' => 'Subkegiatan Test',
            'kode_rekening' => '5.1.02.01.01.0024',
            'nama_rekening' => 'Belanja ATK',
            'pagu_murni' => 10000000,
            'pagu_perubahan' => 10000000,
            'kategori_belanja' => 'B.1',
            'is_leaf' => true,
        ]);

        $kuitansi = Kuitansi::create([
            'unit_kerja_id' => $this->pataruman->id,
            'anggaran_rekening_id' => $rekening->id,
            'user_id' => $this->operatorUser->id,
            'nomor_kuitansi' => 'KW-UM-TAX-01',
            'bulan_anggaran' => 5,
            'tanggal_transaksi' => '2026-05-10',
            'uraian' => 'ATK',
            'nama_penerima' => 'Toko A',
            'nominal_bruto' => 1000000,
            'total_pajak' => 0,
            'nominal_neto' => 1000000,
            'status' => 'DRAFT',
        ]);

        KuitansiPajak::create([
            'kuitansi_id' => $kuitansi->id,
            'kode_pajak' => 'PPN_11',
            'nama_pajak' => 'PPN 11%',
            'tarif' => 0.11,
            'tipe_tarif' => 'PERSENTASE_DPP',
            'dpp' => 1000000,
            'nominal' => 110000,
            'ntpn' => 'NTPN123456',
            'ntpn_updated_by' => $ntpnUpdater->id,
        ]);

        $this->actingAs($this->adminUser)
            ->deleteJson('/api/v1/users/'.$ntpnUpdater->id)
            ->assertStatus(422);

        $complianceUpdater = User::factory()->create([
            'unit_kerja_id' => $this->kecamatan->id,
            'role' => 'SEKMAT',
        ]);
        PengaturanKepatuhan::create([
            'key' => 'test_gate_guard',
            'value' => true,
            'updated_by' => $complianceUpdater->id,
        ]);
        $this->actingAs($this->adminUser)
            ->deleteJson('/api/v1/users/'.$complianceUpdater->id)
            ->assertStatus(422);

        $bundleDocUpdater = User::factory()->create([
            'unit_kerja_id' => $this->kecamatan->id,
            'role' => 'SEKMAT',
        ]);
        MasterDokumenBundel::create([
            'jenis_bundel' => 'SPP_GU',
            'kode_dokumen' => 'DOC_GUARD_TEST',
            'nama_dokumen' => 'Dokumen Guard',
            'is_required' => false,
            'is_active' => true,
            'urutan' => 99,
            'updated_by' => $bundleDocUpdater->id,
        ]);
        $this->actingAs($this->adminUser)
            ->deleteJson('/api/v1/users/'.$bundleDocUpdater->id)
            ->assertStatus(422);
    }

    public function test_case_insensitive_username_returns_422_and_last_admin_demotion_is_blocked(): void
    {
        // Username beda kapitalisasi yang sudah ada -> 422 (bukan 500 PG16)
        $this->actingAs($this->adminUser)->postJson('/api/v1/users', [
            'name' => 'Duplikat Kapital',
            'username' => strtoupper($this->operatorUser->username),
            'password' => 'password123',
            'role' => 'BPP',
            'unit_kerja_id' => $this->pataruman->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['username']);

        // sub_kegiatan_codes yang tidak ada di anggaran_rekening unit terkait -> 422
        $this->actingAs($this->adminUser)->postJson('/api/v1/users', [
            'name' => 'PPTK Kode Salah',
            'username' => 'pptk.kodesalah',
            'password' => 'password123',
            'role' => 'PPTK_KEL',
            'unit_kerja_id' => $this->pataruman->id,
            'sub_kegiatan_codes' => ['7.01.99.9.99.9999'],
        ])->assertStatus(422);

        // Demosi admin terakhir (saat hanya tersisa 1 VERIFIKATOR/SEKMAT) ditolak 422
        $otherAdmin = User::factory()->create([
            'unit_kerja_id' => $this->kecamatan->id,
            'role' => 'SEKMAT',
        ]);
        User::whereIn('role', ['VERIFIKATOR', 'SEKMAT'])
            ->where('id', '!=', $otherAdmin->id)
            ->update(['role' => 'BP']);

        $this->actingAs($this->adminUser)->putJson('/api/v1/users/'.$otherAdmin->id, [
            'name' => $otherAdmin->name,
            'username' => $otherAdmin->username,
            'role' => 'BP',
            'unit_kerja_id' => $this->kecamatan->id,
        ])->assertStatus(422);
    }
}
