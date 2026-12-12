<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponseTrait;
use App\Models\MasterDokumenBundel;
use App\Models\MasterSbmItem;
use App\Models\MasterTarifPajak;
use App\Models\PengaturanKepatuhan;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MasterComplianceApiController extends Controller
{
    use ApiResponseTrait;

    /**
     * Mengambil ringkasan pengaturan kepatuhan, tarif pajak, dan item SBM per tahun anggaran.
     */
    public function index(Request $request): JsonResponse
    {
        if ($forbidden = $this->ensureVerifierSkpd($request)) {
            return $forbidden;
        }

        $tahun = $request->filled('tahun_anggaran') ? (int) $request->input('tahun_anggaran') : (int) date('Y');

        return $this->successResponse([
            'tahun_anggaran' => $tahun,
            'settings' => PengaturanKepatuhan::orderBy('key')->get(),
            'tax_rates' => MasterTarifPajak::where('tahun_anggaran', $tahun)
                ->orderBy('kode_pajak')
                ->get(),
            'sbm_items' => MasterSbmItem::where('tahun_anggaran', $tahun)
                ->orderBy('kategori_belanja')
                ->orderBy('kode_sbm')
                ->get(),
        ], 'Data kepatuhan berhasil dimuat.');
    }

    /**
     * Memperbarui toggle pengaturan kepatuhan (ntpn_gate_spp_gu, ntpn_gate_lpj_bpp, sbm_soft_warning_enabled).
     */
    public function updateSetting(Request $request): JsonResponse
    {
        if ($forbidden = $this->ensureVerifierSkpd($request)) {
            return $forbidden;
        }

        $validated = $request->validate([
            'key' => ['required', 'string', 'in:ntpn_gate_spp_gu,ntpn_gate_lpj_bpp,sbm_soft_warning_enabled'],
            'value' => ['required', 'boolean'],
        ]);

        $setting = PengaturanKepatuhan::setValue(
            $validated['key'],
            (bool) $validated['value'],
            $request->user()?->id
        );

        return $this->successResponse($setting, 'Pengaturan kepatuhan berhasil diperbarui.');
    }

    /**
     * Menyimpan atau memperbarui tarif pajak untuk tahun anggaran tertentu.
     */
    public function upsertTaxRate(Request $request): JsonResponse
    {
        if ($forbidden = $this->ensureVerifierSkpd($request)) {
            return $forbidden;
        }

        $validated = $request->validate([
            'tahun_anggaran' => ['required', 'integer', 'min:2020', 'max:2100'],
            'kode_pajak' => ['required', 'string', 'max:40'],
            'nama_pajak' => ['required', 'string', 'max:150'],
            'tarif' => ['required', 'numeric', 'min:0', 'max:1'],
            'ambang_batas' => ['nullable', 'numeric', 'min:0', 'max:9999999999999.99'],
            'nominal_tetap' => ['nullable', 'numeric', 'min:0', 'max:9999999999999.99'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $rate = MasterTarifPajak::updateOrCreate(
            [
                'tahun_anggaran' => (int) $validated['tahun_anggaran'],
                'kode_pajak' => strtoupper(trim($validated['kode_pajak'])),
            ],
            [
                'nama_pajak' => trim($validated['nama_pajak']),
                'tarif' => $validated['tarif'],
                'ambang_batas' => $validated['ambang_batas'] ?? null,
                'nominal_tetap' => $validated['nominal_tetap'] ?? null,
                'is_active' => $validated['is_active'] ?? true,
            ]
        );

        return $this->successResponse($rate, 'Tarif pajak berhasil disimpan.');
    }

    /**
     * Menyimpan atau memperbarui item Standar Biaya Masukan (SBM/SSH).
     */
    public function upsertSbmItem(Request $request): JsonResponse
    {
        if ($forbidden = $this->ensureVerifierSkpd($request)) {
            return $forbidden;
        }

        $validated = $request->validate([
            'tahun_anggaran' => ['required', 'integer', 'min:2020', 'max:2100'],
            'kategori_belanja' => ['required', 'string', 'in:B1_ATK,B2_MAMIN,B3_HONOR,B4_PERJADIN,B5_PEMELIHARAAN,B6_MODAL'],
            'kode_sbm' => ['required', 'string', 'max:40'],
            'uraian_standar' => ['required', 'string', 'max:255'],
            'satuan' => ['required', 'string', 'max:40'],
            'harga_maksimal' => ['required', 'numeric', 'min:0', 'max:9999999999999.99'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $item = MasterSbmItem::updateOrCreate(
            [
                'tahun_anggaran' => (int) $validated['tahun_anggaran'],
                'kode_sbm' => strtoupper(trim($validated['kode_sbm'])),
            ],
            [
                'kategori_belanja' => $validated['kategori_belanja'],
                'uraian_standar' => trim($validated['uraian_standar']),
                'satuan' => trim($validated['satuan']),
                'harga_maksimal' => $validated['harga_maksimal'],
                'is_active' => $validated['is_active'] ?? true,
            ]
        );

        return $this->successResponse($item, 'Item SBM/SSH berhasil disimpan.');
    }

    /**
     * Mengambil daftar konfigurasi dokumen kelengkapan bundel SPJ per jenis bundel.
     */
    public function bundleDocuments(Request $request): JsonResponse
    {
        if ($forbidden = $this->ensureVerifierSkpd($request)) {
            return $forbidden;
        }

        $validated = $request->validate([
            'jenis_bundel' => ['nullable', 'string', 'in:SPP_GU,SPP_TU,SPP_LS,LPJ_BPP'],
        ]);

        $query = MasterDokumenBundel::query()
            ->orderBy('jenis_bundel')
            ->orderBy('urutan')
            ->orderBy('id');

        if (! empty($validated['jenis_bundel'])) {
            $query->where('jenis_bundel', $validated['jenis_bundel']);
        }

        return $this->successResponse($query->get(), 'Daftar dokumen bundel berhasil dimuat.');
    }

    /**
     * Menambahkan item dokumen baru ke konfigurasi bundel (eksklusif PPK / VERIFIKATOR).
     */
    public function storeBundleDocument(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user || (! $user->isVerifierSkpdRole() && ! $user->hasAnyRole(['VERIFIKATOR', 'SEKMAT']))) {
            return $this->errorResponse('FORBIDDEN', 'Hanya PPK Kecamatan (Verifikator / Sekmat) yang berwenang mengatur dokumen bundel.', null, 403);
        }

        if ($request->filled('kode_dokumen')) {
            $request->merge([
                'kode_dokumen' => strtoupper(trim((string) $request->input('kode_dokumen'))),
            ]);
        }

        $validated = $request->validate([
            'jenis_bundel' => ['required', 'string', 'in:SPP_GU,SPP_TU,SPP_LS,LPJ_BPP'],
            'kode_dokumen' => ['nullable', 'string', 'max:40', 'regex:/^[A-Z0-9_-]+$/'],
            'nama_dokumen' => ['required', 'string', 'max:255'],
            'is_required' => ['sometimes', 'boolean'],
        ]);

        $jenis = $validated['jenis_bundel'];

        try {
            $doc = DB::transaction(function () use ($jenis, $validated, $user): MasterDokumenBundel|JsonResponse {
                if (DB::getDriverName() === 'pgsql') {
                    DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['bundle_doc:'.$jenis]);
                }

                $kode = ! empty($validated['kode_dokumen'])
                    ? $validated['kode_dokumen']
                    : $this->generateNextBundleDocumentCode($jenis);

                $exists = MasterDokumenBundel::where('jenis_bundel', $jenis)
                    ->where('kode_dokumen', $kode)
                    ->exists();

                if ($exists) {
                    return $this->errorResponse('DUPLICATE_CODE', "Kode dokumen {$kode} sudah terdaftar pada {$jenis}.", null, 422);
                }

                $nextUrutan = ((int) MasterDokumenBundel::where('jenis_bundel', $jenis)->max('urutan')) + 1;

                return MasterDokumenBundel::create([
                    'jenis_bundel' => $jenis,
                    'kode_dokumen' => $kode,
                    'nama_dokumen' => trim($validated['nama_dokumen']),
                    'is_required' => $validated['is_required'] ?? true,
                    'is_active' => true,
                    'urutan' => $nextUrutan,
                    'updated_by' => $user->id,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            return $this->errorResponse('DUPLICATE_CODE', 'Kode dokumen sudah terdaftar pada jenis bundel ini.', null, 422);
        }

        if ($doc instanceof JsonResponse) {
            return $doc;
        }

        return $this->successResponse($doc, 'Dokumen bundel berhasil ditambahkan.', 201);
    }

    /**
     * Memperbarui nama, status wajib/opsional, atau status aktif dokumen bundel (eksklusif PPK / VERIFIKATOR).
     */
    public function updateBundleDocument(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        if (! $user || (! $user->isVerifierSkpdRole() && ! $user->hasAnyRole(['VERIFIKATOR', 'SEKMAT']))) {
            return $this->errorResponse('FORBIDDEN', 'Hanya PPK Kecamatan (Verifikator / Sekmat) yang berwenang mengatur dokumen bundel.', null, 403);
        }

        $doc = MasterDokumenBundel::findOrFail($id);

        $validated = $request->validate([
            'nama_dokumen' => ['sometimes', 'required', 'string', 'max:255'],
            'is_required' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
            'urutan' => ['sometimes', 'integer', 'min:1', 'max:999'],
        ]);

        $updates = ['updated_by' => $user->id];
        if (array_key_exists('nama_dokumen', $validated)) {
            $updates['nama_dokumen'] = trim($validated['nama_dokumen']);
        }
        if (array_key_exists('is_required', $validated)) {
            $updates['is_required'] = (bool) $validated['is_required'];
        }
        if (array_key_exists('is_active', $validated)) {
            $updates['is_active'] = (bool) $validated['is_active'];
        }
        if (array_key_exists('urutan', $validated)) {
            $updates['urutan'] = (int) $validated['urutan'];
        }

        $doc->update($updates);

        return $this->successResponse($doc->fresh(), 'Konfigurasi dokumen bundel berhasil diperbarui.');
    }

    private function generateNextBundleDocumentCode(string $jenisBundel): string
    {
        $count = MasterDokumenBundel::where('jenis_bundel', $jenisBundel)->count() + 1;
        do {
            $candidate = 'DOC_'.str_pad((string) $count, 2, '0', STR_PAD_LEFT);
            $exists = MasterDokumenBundel::where('jenis_bundel', $jenisBundel)
                ->where('kode_dokumen', $candidate)
                ->exists();
            $count++;
        } while ($exists);

        return $candidate;
    }

    private function ensureVerifierSkpd(Request $request): ?JsonResponse
    {
        $user = $request->user();
        if (! $user || (! $user->isVerifierSkpdRole() && ! $user->hasAnyRole(['VERIFIKATOR', 'SEKMAT']))) {
            return $this->errorResponse('FORBIDDEN', 'Hanya PPK Kecamatan (Verifikator / Sekmat) yang berwenang mengubah pengaturan kepatuhan.', null, 403);
        }

        return null;
    }
}
