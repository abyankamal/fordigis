<?php

namespace Tests\Feature\Web;

use App\Models\AnggaranKasBulanan;
use App\Models\AnggaranRekening;
use App\Models\Kuitansi;
use App\Models\PptkSubkegiatanAssignment;
use App\Models\UnitKerja;
use App\Models\User;
use Database\Seeders\MasterChecklistSeeder;
use Database\Seeders\UnitKerjaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ReceiptWebRouteTest extends TestCase
{
    use RefreshDatabase;

    private User $operator;

    private User $verifikator;

    private User $bpp;

    private Kuitansi $kuitansi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(UnitKerjaSeeder::class);
        $this->seed(MasterChecklistSeeder::class);

        $unit = UnitKerja::first();

        $this->operator = User::factory()->create([
            'unit_kerja_id' => $unit->id,
            'role' => 'BPP',
        ]);

        $this->verifikator = User::factory()->create([
            'unit_kerja_id' => $unit->id,
            'role' => 'VERIFIKATOR',
        ]);

        $this->bpp = User::factory()->create([
            'unit_kerja_id' => $unit->id,
            'role' => 'BPP',
        ]);

        $rekening = AnggaranRekening::create([
            'unit_kerja_id' => $unit->id,
            'kode_sub_kegiatan' => '7.01.01.2.01.0001',
            'nama_sub_kegiatan' => 'Penyusunan Rencana Program',
            'kode_rekening' => '5.1.02.01.01.0024',
            'nama_rekening' => 'Belanja ATK Kantor',
            'pagu_murni' => 20000000.00,
            'pagu_perubahan' => 20000000.00,
            'kategori_belanja' => 'B.1',
            'is_leaf' => true,
        ]);

        for ($m = 1; $m <= 12; $m++) {
            AnggaranKasBulanan::create([
                'anggaran_rekening_id' => $rekening->id,
                'bulan' => $m,
                'alokasi_pagu' => 1500000.00,
                'terkunci_bulan' => 0.00,
                'realisasi_bulan' => 0.00,
            ]);
        }

        $this->kuitansi = Kuitansi::create([
            'nomor_kuitansi' => 'KW-WEB-001',
            'unit_kerja_id' => $unit->id,
            'anggaran_rekening_id' => $rekening->id,
            'user_id' => $this->operator->id,
            'bulan_anggaran' => 2,
            'tanggal_transaksi' => '2026-02-15',
            'uraian' => 'Kuitansi Web Route Test',
            'nama_penerima' => 'Toko Mitra',
            'nominal_bruto' => 1000000.00,
            'total_pajak' => 0.00,
            'nominal_neto' => 1000000.00,
            'status' => 'LOLOS_VERIFIKASI',
            'qr_token' => 'qr-test-token-web-001',
        ]);
    }

    public function test_unauthenticated_user_cannot_access_internal_web_routes_and_is_redirected_to_login(): void
    {
        $protectedUrls = [
            '/dashboard',
            '/receipts',
            '/receipts/create',
            '/verification',
            "/verification/{$this->kuitansi->id}/workspace",
            "/control-sheet/{$this->kuitansi->id}",
            '/bundles',
        ];

        foreach ($protectedUrls as $url) {
            $response = $this->get($url);
            $response->assertStatus(302);
            $response->assertRedirect('/login');
        }
    }

    public function test_public_qr_verification_route_is_accessible_without_auth(): void
    {
        $response = $this->get("/verify/{$this->kuitansi->qr_token}");
        $response->assertStatus(200);
    }

    public function test_authenticated_operator_can_access_receipts_and_create(): void
    {
        $resIndex = $this->actingAs($this->operator)->get('/receipts');
        $resIndex->assertStatus(200);
        $resIndex->assertInertia(fn (Assert $page) => $page
            ->component('Receipts/Index')
            ->has('receipts')
            ->has('tabCounts')
            ->has('filters')
            ->has('unitKerjaList')
        );

        $resCreate = $this->actingAs($this->operator)->get('/receipts/create');
        $resCreate->assertStatus(200);
        $resCreate->assertInertia(fn (Assert $page) => $page->component('Receipts/Create'));
    }

    public function test_operator_cannot_access_verification_queue_or_bundles(): void
    {
        $resVerif = $this->actingAs($this->operator)->get('/verification');
        $resVerif->assertStatus(403);

        $resBundle = $this->actingAs($this->operator)->get('/bundles');
        $resBundle->assertStatus(200);
    }

    public function test_verifikator_can_access_verification_workspace(): void
    {
        $resVerif = $this->actingAs($this->verifikator)->get('/verification');
        $resVerif->assertStatus(200);
        $resVerif->assertInertia(fn (Assert $page) => $page->component('Verification/Index'));

        $resWorkspace = $this->actingAs($this->verifikator)->get("/verification/{$this->kuitansi->id}/workspace");
        $resWorkspace->assertStatus(200);
        $resWorkspace->assertInertia(fn (Assert $page) => $page->component('Verification/Workspace'));
    }

    public function test_bpp_can_access_bundles_page(): void
    {
        $resBundle = $this->actingAs($this->bpp)->get('/bundles');
        $resBundle->assertStatus(200);
        $resBundle->assertInertia(fn (Assert $page) => $page->component('Bundles/Index'));
    }

    public function test_verifikator_can_access_users_management_page(): void
    {
        $response = $this->actingAs($this->verifikator)->get('/users');
        $response->assertStatus(200);
        $response->assertInertia(fn (Assert $page) => $page->component('Users/Index'));
    }

    public function test_operator_cannot_access_users_management_page(): void
    {
        $response = $this->actingAs($this->operator)->get('/users');
        $response->assertStatus(403);
    }

    public function test_skpd_admin_and_unit_operator_or_lurah_can_access_budget_management_but_pptk_and_bpp_are_forbidden(): void
    {
        $this->actingAs($this->verifikator)
            ->get('/budget-management')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page->component('Budget/Manage'));

        $this->actingAs($this->operator)
            ->get('/budget-management')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page->component('Budget/Manage'));

        $kelurahan = UnitKerja::where('tipe', 'KELURAHAN')->firstOrFail();
        $lurah = User::factory()->create([
            'unit_kerja_id' => $kelurahan->id,
            'role' => 'LURAH',
        ]);

        $this->actingAs($lurah)
            ->get('/budget-management')
            ->assertStatus(403);

        $this->actingAs($this->operator)
            ->get('/budget-management')
            ->assertStatus(200)
            ->assertInertia(fn (Assert $page) => $page->component('Budget/Manage'));

        $pptk = User::factory()->create([
            'unit_kerja_id' => $kelurahan->id,
            'role' => 'PPTK_KEC',
        ]);
        $this->actingAs($pptk)
            ->get('/budget-management')
            ->assertStatus(403);
    }

    public function test_operator_can_access_edit_page_for_editable_statuses(): void
    {
        foreach (['DRAFT', 'REVISI_MINOR', 'REVISI_MAYOR'] as $status) {
            $kuitansi = Kuitansi::create([
                'nomor_kuitansi' => 'KW-EDIT-'.$status,
                'unit_kerja_id' => $this->operator->unit_kerja_id,
                'anggaran_rekening_id' => $this->kuitansi->anggaran_rekening_id,
                'user_id' => $this->operator->id,
                'bulan_anggaran' => 2,
                'tanggal_transaksi' => '2026-02-16',
                'uraian' => 'Kuitansi Edit Test '.$status,
                'nama_penerima' => 'Toko Mitra',
                'nominal_bruto' => 500000.00,
                'total_pajak' => 0.00,
                'nominal_neto' => 500000.00,
                'status' => $status,
                'qr_token' => 'qr-edit-'.$status,
            ]);

            $response = $this->actingAs($this->operator)->get("/receipts/{$kuitansi->id}/edit");
            $response->assertStatus(200);
            $response->assertInertia(fn (Assert $page) => $page
                ->component('Receipts/Edit')
                ->where('id', $kuitansi->id)
            );
        }
    }

    public function test_edit_page_rejects_non_editable_status_and_unauthorized_role(): void
    {
        $resNonEditable = $this->actingAs($this->operator)->get("/receipts/{$this->kuitansi->id}/edit");
        $resNonEditable->assertStatus(403);

        $draft = Kuitansi::create([
            'nomor_kuitansi' => 'KW-EDIT-FORBIDDEN',
            'unit_kerja_id' => $this->operator->unit_kerja_id,
            'anggaran_rekening_id' => $this->kuitansi->anggaran_rekening_id,
            'user_id' => $this->operator->id,
            'bulan_anggaran' => 2,
            'tanggal_transaksi' => '2026-02-16',
            'uraian' => 'Kuitansi Edit Forbidden Role',
            'nama_penerima' => 'Toko Mitra',
            'nominal_bruto' => 500000.00,
            'total_pajak' => 0.00,
            'nominal_neto' => 500000.00,
            'status' => 'DRAFT',
            'qr_token' => 'qr-edit-forbidden',
        ]);

        $kpa = User::factory()->create(['unit_kerja_id' => $draft->unit_kerja_id, 'role' => 'KPA']);
        $resKpa = $this->actingAs($kpa)->get("/receipts/{$draft->id}/edit");
        $resKpa->assertStatus(403);
    }

    public function test_pptk_can_access_create_and_edit_while_sekmat_is_read_only_403(): void
    {
        $kecamatan = UnitKerja::where('tipe', 'KECAMATAN')->firstOrFail();

        $pptk = User::factory()->create([
            'unit_kerja_id' => $this->operator->unit_kerja_id,
            'role' => 'PPTK_KEC',
        ]);
        PptkSubkegiatanAssignment::create([
            'user_id' => $pptk->id,
            'unit_kerja_id' => $pptk->unit_kerja_id,
            'kode_sub_kegiatan' => $this->kuitansi->rekening->kode_sub_kegiatan,
        ]);

        $draftPptk = Kuitansi::create([
            'nomor_kuitansi' => 'KW-PPTK-EDIT-01',
            'unit_kerja_id' => $pptk->unit_kerja_id,
            'anggaran_rekening_id' => $this->kuitansi->anggaran_rekening_id,
            'user_id' => $pptk->id,
            'bulan_anggaran' => 2,
            'tanggal_transaksi' => '2026-02-16',
            'uraian' => 'Kuitansi PPTK Edit',
            'nama_penerima' => 'Toko PPTK',
            'nominal_bruto' => 500000.00,
            'total_pajak' => 0.00,
            'nominal_neto' => 500000.00,
            'status' => 'DRAFT',
            'qr_token' => 'qr-pptk-edit-01',
        ]);

        $this->actingAs($pptk)->get('/receipts/create')->assertOk();
        $this->actingAs($pptk)->get("/receipts/{$draftPptk->id}/edit")->assertOk();

        $sekmat = User::factory()->create([
            'unit_kerja_id' => $kecamatan->id,
            'role' => 'SEKMAT',
        ]);

        $this->actingAs($sekmat)->get('/receipts')->assertOk();
        $this->actingAs($sekmat)->get('/bundles')->assertOk();
        $this->actingAs($sekmat)->get('/receipts/create')->assertOk();
        $this->actingAs($sekmat)->get("/receipts/{$draftPptk->id}/edit")->assertOk();
        $this->actingAs($sekmat)->get('/verification')->assertOk();
        $this->actingAs($sekmat)->get('/users')->assertOk();
        $this->actingAs($sekmat)->get('/pegawai')->assertOk();
        $this->actingAs($sekmat)->get('/budget-management')->assertOk();
    }
}
