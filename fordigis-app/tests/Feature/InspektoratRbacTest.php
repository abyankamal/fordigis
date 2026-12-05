<?php

namespace Tests\Feature;

use App\Models\AnggaranRekening;
use App\Models\Kuitansi;
use App\Models\UnitKerja;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InspektoratRbacTest extends TestCase
{
    use RefreshDatabase;

    private UnitKerja $kecamatan;

    private UnitKerja $kelurahan;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->kecamatan = UnitKerja::create([
            'kode_unit' => '7.01.0.00.0.00.41.0000',
            'nama_unit' => 'Kecamatan Tarogong Kidul',
            'tipe' => 'KECAMATAN',
            'is_active' => true,
        ]);

        $this->kelurahan = UnitKerja::create([
            'kode_unit' => '7.01.0.00.0.00.41.0001',
            'nama_unit' => 'Kelurahan Sukagalih',
            'tipe' => 'KELURAHAN',
            'is_active' => true,
        ]);

        $this->admin = User::factory()->create([
            'role' => 'VERIFIKATOR',
            'unit_kerja_id' => $this->kecamatan->id,
        ]);
    }

    public function test_admin_can_create_inspektorat_only_on_kecamatan_unit(): void
    {
        $this->actingAs($this->admin)
            ->postJson('/api/v1/users', [
                'name' => 'Auditor Inspektorat',
                'username' => 'auditor.inspektorat',
                'password' => 'Password123!',
                'role' => 'INSPEKTORAT',
                'unit_kerja_id' => $this->kelurahan->id,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['role']);

        $res = $this->actingAs($this->admin)
            ->postJson('/api/v1/users', [
                'name' => 'Auditor Inspektorat',
                'username' => 'auditor.inspektorat',
                'password' => 'Password123!',
                'role' => 'INSPEKTORAT',
                'unit_kerja_id' => $this->kecamatan->id,
            ])
            ->assertCreated();

        $auditor = User::findOrFail($res->json('data.id'));
        $this->assertTrue($auditor->isReadOnlyRole());
        $this->assertTrue($auditor->isSkpdWide());
        $this->assertFalse($auditor->isKelurahanScoped());
    }

    public function test_inspektorat_has_skpd_wide_read_access_and_is_blocked_from_mutations(): void
    {
        $auditor = User::factory()->create([
            'role' => 'INSPEKTORAT',
            'unit_kerja_id' => $this->kecamatan->id,
        ]);

        $bppKel = User::factory()->create([
            'role' => 'BPP',
            'unit_kerja_id' => $this->kelurahan->id,
        ]);

        $rekKel = AnggaranRekening::create([
            'unit_kerja_id' => $this->kelurahan->id,
            'tahun_anggaran' => 2026,
            'kode_sub_kegiatan' => '7.01.03.2.02.0001',
            'nama_sub_kegiatan' => 'Pelayanan Kelurahan',
            'kode_rekening' => '5.1.02.01.01.0001',
            'nama_rekening' => 'Belanja ATK',
            'pagu_tahunan' => 5000000,
            'is_leaf' => true,
        ]);

        $kuitansiKel = Kuitansi::create([
            'unit_kerja_id' => $this->kelurahan->id,
            'anggaran_rekening_id' => $rekKel->id,
            'user_id' => $bppKel->id,
            'nomor_kuitansi' => 'KW-INSP-001',
            'bulan_anggaran' => 4,
            'tanggal_transaksi' => '2026-04-10',
            'uraian' => 'ATK Kelurahan',
            'nama_penerima' => 'Toko ATK',
            'nominal_bruto' => 100000,
            'total_pajak' => 0,
            'nominal_neto' => 100000,
            'status' => 'LOLOS_VERIFIKASI',
        ]);

        // Read access SKPD-wide
        $this->actingAs($auditor)->getJson('/api/v1/budget/summary')->assertOk();
        $this->actingAs($auditor)->getJson('/api/v1/receipts')->assertOk();
        $this->actingAs($auditor)->getJson("/api/v1/receipts/{$kuitansiKel->id}")->assertOk();
        $this->actingAs($auditor)->getJson("/api/v1/control-sheet/{$kuitansiKel->id}")->assertOk();
        $this->actingAs($auditor)->getJson('/api/v1/bundles')->assertOk();

        // Write / approval endpoints blocked with 403
        $this->actingAs($auditor)->postJson('/api/v1/receipts', [])->assertForbidden();
        $this->actingAs($auditor)->postJson('/api/v1/bundles', [])->assertForbidden();
        $this->actingAs($auditor)->postJson('/api/v1/users', [])->assertForbidden();
        $this->actingAs($auditor)->postJson('/api/v1/sppd-assignments', [])->assertForbidden();
    }
}
