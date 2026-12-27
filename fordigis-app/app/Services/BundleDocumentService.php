<?php

namespace App\Services;

use App\Exceptions\ForbiddenActionException;
use App\Models\MasterDokumenBundel;
use App\Models\PengajuanSpj;
use App\Models\PengajuanSpjDokumen;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class BundleDocumentService
{
    /**
     * Template standar 9 Dokumen Wajib Bagian A untuk pengesahan SPP / LPJ.
     *
     * @var array<int, array{id: string, name: string, required: bool, checked: bool}>
     */
    protected array $defaultChecklistBagianA = [
        ['id' => 'A_01', 'name' => 'Nota Pencairan Dana (NPD)', 'required' => true, 'checked' => false],
        ['id' => 'A_02', 'name' => 'Lembar Pengiriman SPJ', 'required' => true, 'checked' => false],
        ['id' => 'A_03', 'name' => 'Berita Acara Pemeriksaan Kas (BAP Kas)', 'required' => true, 'checked' => false],
        ['id' => 'A_04', 'name' => 'Register Penutupan Kas', 'required' => true, 'checked' => false],
        ['id' => 'A_05', 'name' => 'Laporan Pengeluaran Kas', 'required' => true, 'checked' => false],
        ['id' => 'A_06', 'name' => 'SPJ Fungsional', 'required' => true, 'checked' => false],
        ['id' => 'A_07', 'name' => 'Buku Kas Umum (BKU)', 'required' => true, 'checked' => false],
        ['id' => 'A_08', 'name' => 'Buku Pembantu Pajak', 'required' => true, 'checked' => false],
        ['id' => 'A_09', 'name' => 'Rekening Koran Bank Penampung', 'required' => true, 'checked' => false],
    ];

    /**
     * @return array<int, array{id: string, name: string, required: bool, checked: bool}>
     */
    public function defaultChecklistBagianA(): array
    {
        return $this->defaultChecklistBagianA;
    }

    /**
     * Mengunggah berkas atau menyisipkan tautan eksternal dokumen kelengkapan bundel (hanya saat status DRAFT).
     *
     * @return array<string, mixed>
     */
    public function uploadBundleDocument(int|string $bundleId, string $kodeDokumen, ?UploadedFile $file, User $actor, ?string $externalUrl = null): array
    {
        if ($actor->isReadOnlyRole()) {
            throw new InvalidArgumentException('Peran monitoring read-only tidak berwenang mengunggah dokumen bundel.');
        }

        if (! preg_match('/^[A-Z0-9_-]+$/', $kodeDokumen)) {
            throw new InvalidArgumentException('Format kode dokumen tidak valid.');
        }

        $normalizedUrl = $externalUrl !== null ? trim($externalUrl) : null;
        if ($normalizedUrl === '') {
            $normalizedUrl = null;
        }

        if (($file === null && $normalizedUrl === null) || ($file !== null && $normalizedUrl !== null)) {
            throw new InvalidArgumentException('Pilih salah satu: unggah berkas file atau sisipkan tautan URL eksternal.');
        }

        if ($normalizedUrl !== null) {
            if (! filter_var($normalizedUrl, FILTER_VALIDATE_URL) || ! str_starts_with(strtolower($normalizedUrl), 'https://')) {
                throw new InvalidArgumentException('Tautan eksternal wajib menggunakan format URL https:// yang valid.');
            }
        }

        return DB::transaction(function () use ($bundleId, $kodeDokumen, $file, $normalizedUrl, $actor) {
            $bundle = PengajuanSpj::resolveOrFailByIdOrNumber($bundleId, ['dokumen'], lockForUpdate: true);

            $this->assertCanMutateUnitBundle($actor, $bundle, 'Anda tidak berwenang mengunggah dokumen pada bundel unit kerja lain.');

            if ($bundle->status_bundel !== 'DRAFT') {
                throw new InvalidArgumentException("Dokumen hanya dapat diunggah saat bundel berstatus DRAFT. Status saat ini: {$bundle->status_bundel}.");
            }

            $config = MasterDokumenBundel::active()
                ->where('jenis_bundel', $bundle->jenis_bundel)
                ->where('kode_dokumen', $kodeDokumen)
                ->first();

            if (! $config) {
                throw new InvalidArgumentException("Kode dokumen {$kodeDokumen} tidak terdaftar atau tidak aktif untuk {$bundle->jenis_bundel}.");
            }

            $existing = PengajuanSpjDokumen::where('pengajuan_spj_id', $bundle->id)
                ->where('kode_dokumen', $kodeDokumen)
                ->first();

            $storedPath = null;
            if ($file !== null) {
                $mime = (string) ($file->getMimeType() ?? '');
                if (! in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true)) {
                    throw new InvalidArgumentException('Tipe berkas dokumen bundel tidak diizinkan (wajib PDF, JPG, atau PNG).');
                }

                $tahun = $bundle->tahun_anggaran ?: date('Y');
                $storedPath = $file->store("bundles/{$tahun}/{$bundle->id}", 'local');
                $payload = [
                    'nama_dokumen' => $config->nama_dokumen,
                    'source_type' => 'FILE',
                    'external_url' => null,
                    'file_path' => $storedPath,
                    'file_name' => $file->getClientOriginalName(),
                    'file_size' => (int) $file->getSize(),
                    'mime_type' => $mime,
                    'uploaded_by' => $actor->id,
                ];
            } else {
                $host = parse_url((string) $normalizedUrl, PHP_URL_HOST);
                $payload = [
                    'nama_dokumen' => $config->nama_dokumen,
                    'source_type' => 'LINK',
                    'external_url' => $normalizedUrl,
                    'file_path' => null,
                    'file_name' => is_string($host) && $host !== '' ? $host : 'Link Eksternal',
                    'file_size' => 0,
                    'mime_type' => 'text/uri-list',
                    'uploaded_by' => $actor->id,
                ];
            }

            try {
                if ($existing) {
                    $oldPath = $existing->file_path;
                    $existing->update($payload);
                    if ($oldPath && $oldPath !== $storedPath) {
                        DB::afterCommit(function () use ($oldPath): void {
                            if (Storage::disk('local')->exists($oldPath)) {
                                Storage::disk('local')->delete($oldPath);
                            }
                        });
                    }
                    $record = $existing->fresh();
                } else {
                    $record = PengajuanSpjDokumen::create(array_merge([
                        'pengajuan_spj_id' => $bundle->id,
                        'kode_dokumen' => $kodeDokumen,
                    ], $payload));
                }
            } catch (\Throwable $e) {
                if ($storedPath && Storage::disk('local')->exists($storedPath)) {
                    Storage::disk('local')->delete($storedPath);
                }

                throw $e;
            }

            return [
                'id' => $record->id,
                'kode_dokumen' => $record->kode_dokumen,
                'source_type' => $record->source_type ?? 'FILE',
                'external_url' => $record->external_url,
                'file_name' => $record->file_name,
                'file_size' => (int) $record->file_size,
                'mime_type' => $record->mime_type,
                'preview_url' => ($record->source_type ?? 'FILE') === 'LINK'
                    ? null
                    : "/api/v1/bundles/{$bundle->id}/documents/{$record->kode_dokumen}/preview",
            ];
        });
    }

    /**
     * Menghapus berkas dokumen kelengkapan bundel (hanya saat status DRAFT).
     */
    public function deleteBundleDocument(int|string $bundleId, string $kodeDokumen, User $actor): void
    {
        if ($actor->isReadOnlyRole()) {
            throw new InvalidArgumentException('Peran monitoring read-only tidak berwenang menghapus dokumen bundel.');
        }

        if (! preg_match('/^[A-Z0-9_-]+$/', $kodeDokumen)) {
            throw new InvalidArgumentException('Format kode dokumen tidak valid.');
        }

        DB::transaction(function () use ($bundleId, $kodeDokumen, $actor) {
            $bundle = PengajuanSpj::resolveOrFailByIdOrNumber($bundleId, lockForUpdate: true);

            $this->assertCanMutateUnitBundle($actor, $bundle, 'Anda tidak berwenang menghapus dokumen pada bundel unit kerja lain.');

            if ($bundle->status_bundel !== 'DRAFT') {
                throw new InvalidArgumentException("Dokumen hanya dapat dihapus saat bundel berstatus DRAFT. Status saat ini: {$bundle->status_bundel}.");
            }

            $doc = PengajuanSpjDokumen::where('pengajuan_spj_id', $bundle->id)
                ->where('kode_dokumen', $kodeDokumen)
                ->firstOrFail();

            $path = $doc->file_path;
            $doc->delete();

            if ($path) {
                DB::afterCommit(function () use ($path): void {
                    if (Storage::disk('local')->exists($path)) {
                        Storage::disk('local')->delete($path);
                    }
                });
            }
        });
    }

    /**
     * Mengambil metadata dokumen bundel untuk preview aman (dengan validasi unit kerja).
     */
    public function getBundleDocumentForPreview(int|string $bundleId, string $kodeDokumen, User $actor): PengajuanSpjDokumen
    {
        if (! preg_match('/^[A-Z0-9_-]+$/', $kodeDokumen)) {
            throw new InvalidArgumentException('Format kode dokumen tidak valid.');
        }

        $bundle = PengajuanSpj::resolveOrFailByIdOrNumber($bundleId);

        $this->assertCanAccessUnitBundle($actor, $bundle, 'Anda tidak berwenang mengakses dokumen bundel dari unit kerja lain.');

        return PengajuanSpjDokumen::where('pengajuan_spj_id', $bundle->id)
            ->where('kode_dokumen', $kodeDokumen)
            ->firstOrFail();
    }

    public function assertCanAccessUnitBundle(?User $actor, PengajuanSpj $bundle, string $message): void
    {
        if ($actor && ! $actor->isSkpdWide() && ($actor->unit_kerja_id === null || (int) $bundle->unit_kerja_id !== (int) $actor->unit_kerja_id)) {
            throw new ForbiddenActionException($message);
        }
    }

    public function assertCanMutateUnitBundle(?User $actor, PengajuanSpj $bundle, string $message): void
    {
        $this->assertCanAccessUnitBundle($actor, $bundle, $message);

        if ($actor && $bundle->jenis_bundel === 'LPJ_BPP'
            && ($actor->unit_kerja_id === null || (int) $bundle->unit_kerja_id !== (int) $actor->unit_kerja_id)) {
            throw new ForbiddenActionException('Bundel LPJ_BPP hanya dapat diubah oleh BPP Kelurahan pemilik bundel.');
        }

        if ($actor && $actor->isKelurahanScoped() && $bundle->jenis_bundel !== 'LPJ_BPP') {
            throw new ForbiddenActionException('Pengguna Kelurahan hanya berwenang mengubah bundel berjenis LPJ_BPP.');
        }
    }

    /**
     * Memuat seluruh konfigurasi dokumen bundel terkelompok per jenis_bundel untuk mencegah N+1.
     *
     * @return Collection<string, Collection<int, MasterDokumenBundel>>
     */
    public function preloadConfigsByJenis(): Collection
    {
        return MasterDokumenBundel::query()
            ->orderBy('urutan')
            ->orderBy('id')
            ->get()
            ->groupBy('jenis_bundel');
    }

    /**
     * Meresolve checklist dokumen bundel: live untuk DRAFT/MENUNGGU_PPK, snapshot untuk DISETUJUI_PPK/SYNCED_SIPD.
     *
     * @return array<int, array<string, mixed>>
     */
    public function resolveChecklistForBundle(PengajuanSpj $bundle, ?Collection $preloadedConfigs = null): array
    {
        $uploadedByCode = $bundle->relationLoaded('dokumen')
            ? $bundle->dokumen->keyBy('kode_dokumen')
            : $bundle->dokumen()->get()->keyBy('kode_dokumen');

        $formatUpload = static function (?PengajuanSpjDokumen $doc) use ($bundle): ?array {
            if (! $doc) {
                return null;
            }

            $sourceType = $doc->source_type ?? 'FILE';

            return [
                'id' => $doc->id,
                'source_type' => $sourceType,
                'external_url' => $doc->external_url,
                'file_name' => $doc->file_name,
                'file_size' => (int) $doc->file_size,
                'mime_type' => $doc->mime_type,
                'preview_url' => $sourceType === 'LINK'
                    ? null
                    : "/api/v1/bundles/{$bundle->id}/documents/{$doc->kode_dokumen}/preview",
            ];
        };

        if (in_array($bundle->status_bundel, ['DISETUJUI_PPK', 'SYNCED_SIPD'], true) && ! empty($bundle->checklist_bagian_a)) {
            return array_map(function (array $item) use ($uploadedByCode, $formatUpload) {
                $kode = $item['id'] ?? '';
                $item['uploaded_file'] = $formatUpload($uploadedByCode->get($kode));

                return $item;
            }, $bundle->checklist_bagian_a);
        }

        $allConfigs = $preloadedConfigs
            ? ($preloadedConfigs->get($bundle->jenis_bundel) ?? collect())
            : MasterDokumenBundel::forJenisBundel($bundle->jenis_bundel)->get();

        if ($allConfigs->isEmpty()) {
            return array_map(function (array $item) use ($uploadedByCode, $formatUpload) {
                $item['uploaded_file'] = $formatUpload($uploadedByCode->get($item['id']));

                return $item;
            }, $this->defaultChecklistBagianA);
        }

        $configs = $allConfigs->filter(fn (MasterDokumenBundel $cfg) => (bool) $cfg->is_active)->values();

        return $configs->map(function (MasterDokumenBundel $cfg) use ($uploadedByCode, $formatUpload) {
            return [
                'id' => $cfg->kode_dokumen,
                'name' => $cfg->nama_dokumen,
                'required' => (bool) $cfg->is_required,
                'checked' => false,
                'uploaded_file' => $formatUpload($uploadedByCode->get($cfg->kode_dokumen)),
            ];
        })->values()->all();
    }
}
