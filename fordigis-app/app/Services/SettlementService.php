<?php

namespace App\Services;

use App\Contracts\BudgetReservationServiceInterface;
use App\Exceptions\ForbiddenActionException;
use App\Models\Kuitansi;
use App\Models\MasterDokumenBundel;
use App\Models\PengajuanSpj;
use App\Models\PengajuanSpjDokumen;
use App\Models\PengajuanSpjItem;
use App\Models\PengaturanKepatuhan;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class SettlementService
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

    protected AuditTrailService $auditTrailService;

    public function __construct(
        protected BudgetReservationServiceInterface $budgetService,
        ?AuditTrailService $auditTrailService = null
    ) {
        $this->auditTrailService = $auditTrailService ?? app(AuditTrailService::class);
    }

    /**
     * Membuat bundel pengajuan SPJ baru dan menggabungkan kuitansi lolos verifikasi.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, int|string>  $kuitansiIds
     */
    public function createBundle(array $data, array $kuitansiIds, User $user): PengajuanSpj
    {
        if (empty($kuitansiIds)) {
            throw new InvalidArgumentException('Bundel pengajuan SPJ wajib menyertakan minimal 1 kuitansi.');
        }

        if ($user->isReadOnlyRole()) {
            throw new InvalidArgumentException('Peran monitoring read-only (Lurah/Camat) hanya memiliki akses baca terhadap bundel SPJ.');
        }

        if (! $user->isSkpdWide() && $user->unit_kerja_id === null) {
            throw new InvalidArgumentException('Akun Anda belum terhubung dengan unit kerja.');
        }

        $tahun = (int) ($data['tahun_anggaran'] ?? date('Y'));
        $bulan = (int) ($data['bulan_periode'] ?? date('n'));
        $jenis = (string) ($data['jenis_bundel'] ?? 'SPP_GU');

        if ($user->isSkpdWide()) {
            if ($jenis === 'LPJ_BPP') {
                throw new InvalidArgumentException('Bundel LPJ_BPP hanya dapat dibuat oleh BPP Kelurahan.');
            }
            $unitId = $data['unit_kerja_id'] ?? $user->unit_kerja_id;
        } else {
            if ($user->isKelurahanScoped() && $jenis !== 'LPJ_BPP') {
                throw new InvalidArgumentException('Bendahara Pengeluaran Pembantu di Kelurahan hanya berwenang membuat bundel berjenis LPJ_BPP.');
            }
            if (! $user->isKelurahanScoped() && $jenis === 'LPJ_BPP') {
                throw new InvalidArgumentException('Bundel LPJ_BPP hanya dapat dibuat oleh BPP Kelurahan.');
            }
            $unitId = $user->unit_kerja_id;
        }

        if (! $unitId) {
            throw new InvalidArgumentException('Unit kerja pengaju SPJ wajib ditentukan.');
        }

        $bulanStr = str_pad((string) $bulan, 2, '0', STR_PAD_LEFT);
        $prefix = "BND-{$jenis}/{$tahun}/{$bulanStr}/";
        $isAutoNumber = blank($data['nomor_bundel'] ?? null);
        $maxAttempts = $isAutoNumber ? 3 : 1;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                return DB::transaction(function () use (
                    $prefix,
                    $unitId,
                    $user,
                    $jenis,
                    $tahun,
                    $bulan,
                    $kuitansiIds,
                    $data,
                    $isAutoNumber
                ) {
                    $nomorBundel = $isAutoNumber ? $this->generateNextNomorBundel($prefix) : (string) $data['nomor_bundel'];
                    // 1. Validasi seluruh kuitansi: harus LOLOS_VERIFIKASI dan belum aktif di bundel lain
                    $numericIds = [];
                    $nomorList = [];
                    foreach ($kuitansiIds as $identifier) {
                        $str = (string) $identifier;
                        if (preg_match('/^[1-9][0-9]*$/', $str) === 1 && filter_var($str, FILTER_VALIDATE_INT) !== false) {
                            $numericIds[] = (int) $str;
                        } else {
                            $nomorList[] = $str;
                        }
                    }

                    $receipts = ($numericIds === [] && $nomorList === [])
                        ? collect()
                        : Kuitansi::where(function ($q) use ($numericIds, $nomorList) {
                            if ($numericIds !== []) {
                                $q->whereIn('id', $numericIds);
                            }
                            if ($nomorList !== []) {
                                $method = $numericIds !== [] ? 'orWhereIn' : 'whereIn';
                                $q->{$method}('nomor_kuitansi', $nomorList);
                            }
                        })
                            ->orderBy('id', 'asc')
                            ->lockForUpdate()
                            ->get();

                    if ($receipts->count() !== count(array_unique($kuitansiIds))) {
                        throw new InvalidArgumentException('Beberapa kuitansi yang dipilih tidak ditemukan dalam sistem.');
                    }

                    foreach ($receipts as $r) {
                        if ($r->status !== 'LOLOS_VERIFIKASI') {
                            throw new InvalidArgumentException(
                                "Kuitansi {$r->nomor_kuitansi} berstatus '{$r->status}', hanya kuitansi LOLOS_VERIFIKASI yang dapat dibundel."
                            );
                        }

                        if (! $user->isSkpdWide() && (int) $r->unit_kerja_id !== (int) $user->unit_kerja_id) {
                            throw new InvalidArgumentException(
                                "Kuitansi {$r->nomor_kuitansi} berasal dari unit kerja lain. Anda hanya dapat membundel kuitansi unit kerja sendiri."
                            );
                        }
                    }

                    // 2. Buat record Pengajuan SPJ
                    $bundle = PengajuanSpj::create([
                        'nomor_bundel' => $nomorBundel,
                        'unit_kerja_id' => $unitId,
                        'user_id' => $user->id,
                        'jenis_bundel' => $jenis,
                        'tahun_anggaran' => $tahun,
                        'bulan_periode' => $bulan,
                        'total_bruto' => 0.00,
                        'total_pajak' => 0.00,
                        'total_neto' => 0.00,
                        'status_bundel' => 'DRAFT',
                        'nomor_spp_sipd' => $data['nomor_spp_sipd'] ?? null,
                        'checklist_bagian_a' => $data['checklist_bagian_a'] ?? $this->defaultChecklistBagianA,
                    ]);

                    // 3. Masukkan setiap kuitansi ke pengajuan_spj_item dengan no urut ordner
                    $order = 1;
                    foreach ($receipts as $receipt) {
                        try {
                            PengajuanSpjItem::create([
                                'pengajuan_spj_id' => $bundle->id,
                                'kuitansi_id' => $receipt->id,
                                'no_urut_ordner' => $order++,
                                'status_item' => 'AKTIF',
                            ]);
                        } catch (QueryException $e) {
                            if (str_contains($e->getMessage(), 'uq_satu_kuitansi_aktif') || in_array((string) $e->getCode(), ['23000', '23505'], true)) {
                                throw new InvalidArgumentException(
                                    "Kuitansi {$receipt->nomor_kuitansi} gagal dibundel karena telah aktif pada pengajuan SPJ lain (Proteksi Anti-Klaim Ganda)."
                                );
                            }
                            throw $e;
                        }

                        // Update status kuitansi menjadi DIBUNDEL
                        $receipt->update(['status' => 'DIBUNDEL']);

                        $this->auditTrailService->log(
                            $receipt,
                            'BUNDLED',
                            'LOLOS_VERIFIKASI',
                            'DIBUNDEL',
                            "Kuitansi dimasukkan ke dalam bundel SPJ {$nomorBundel}",
                            $user,
                            ['pengajuan_spj_id' => $bundle->id, 'nomor_bundel' => $nomorBundel]
                        );
                    }

                    // 4. Hitung akumulasi total bruto, pajak, dan neto
                    $bundle->recalculateTotals();

                    return $bundle->fresh(['unitKerja', 'creator', 'activeItems.kuitansi.rekening']);
                });
            } catch (QueryException $e) {
                if ($this->isAutoNumberUniqueViolation($e, 'nomor_bundel')) {
                    if (! $isAutoNumber) {
                        throw new InvalidArgumentException("Nomor bundel '{$data['nomor_bundel']}' sudah digunakan.");
                    }

                    if ($attempt < $maxAttempts) {
                        continue;
                    }
                }

                throw $e;
            }
        }

        throw new \RuntimeException('Gagal membuat nomor bundel unik setelah beberapa percobaan.');
    }

    private function isAutoNumberUniqueViolation(QueryException $e, string $column): bool
    {
        $isUniqueCode = in_array((string) $e->getCode(), ['23000', '23505'], true);

        return $isUniqueCode && str_contains($e->getMessage(), $column);
    }

    /**
     * Mengeluarkan kuitansi bermasalah dari bundel aktif (Unbundle).
     */
    public function unbundleReceipt(int|string $bundleId, int|string $kuitansiId, ?string $reason = null, ?User $actor = null): bool
    {
        if ($actor && $actor->isReadOnlyRole()) {
            throw new InvalidArgumentException('Peran monitoring read-only (Lurah/Camat) tidak berwenang mengeluarkan kuitansi dari bundel.');
        }

        return DB::transaction(function () use ($bundleId, $kuitansiId, $reason, $actor) {
            $bundle = PengajuanSpj::resolveOrFailByIdOrNumber($bundleId, lockForUpdate: true);

            $this->assertCanMutateUnitBundle($actor, $bundle, 'Anda tidak berwenang mengeluarkan kuitansi dari bundel unit lain.');

            if ($bundle->status_bundel !== 'DRAFT') {
                throw new InvalidArgumentException("Kuitansi hanya dapat dikeluarkan saat bundel berstatus DRAFT. Status bundel {$bundle->nomor_bundel} saat ini: {$bundle->status_bundel}.");
            }

            $kuitansi = Kuitansi::resolveByIdOrNumber($kuitansiId, lockForUpdate: true);

            $item = $kuitansi
                ? PengajuanSpjItem::where('pengajuan_spj_id', $bundle->id)
                    ->where('kuitansi_id', $kuitansi->id)
                    ->where('status_item', 'AKTIF')
                    ->lockForUpdate()
                    ->first()
                : null;

            if (! $item) {
                throw new InvalidArgumentException('Kuitansi tidak ditemukan dalam keadaan aktif pada bundel SPJ ini.');
            }

            // 1. Ubah status item menjadi DIKELUARKAN (membebaskan active_kuitansi_id via stored column)
            $item->update(['status_item' => 'DIKELUARKAN']);

            // 2. Kembalikan status kuitansi ke LOLOS_VERIFIKASI agar bisa dibundel ulang nanti
            $kuitansi->update(['status' => 'LOLOS_VERIFIKASI']);

            $this->auditTrailService->log(
                $kuitansi,
                'UNBUNDLED',
                'DIBUNDEL',
                'LOLOS_VERIFIKASI',
                $reason ?? "Kuitansi dikeluarkan dari bundel SPJ {$bundle->nomor_bundel}",
                $actor,
                ['pengajuan_spj_id' => $bundle->id, 'nomor_bundel' => $bundle->nomor_bundel]
            );

            // 3. Hitung ulang total bundel
            $bundle->recalculateTotals();

            return true;
        });
    }

    /**
     * Mengajukan bundel SPJ berstatus DRAFT ke PPK (VERIFIKATOR) untuk pemeriksaan Bagian A.
     */
    public function submitForPpk(int|string $bundleId, ?User $actor = null): PengajuanSpj
    {
        if ($actor && $actor->isReadOnlyRole()) {
            throw new InvalidArgumentException('Peran monitoring read-only tidak berwenang mengajukan bundel SPJ ke PPK.');
        }

        return DB::transaction(function () use ($bundleId, $actor) {
            $bundle = PengajuanSpj::resolveOrFailByIdOrNumber($bundleId, lockForUpdate: true);

            $this->assertCanMutateUnitBundle($actor, $bundle, 'Anda tidak berwenang mengajukan bundel SPJ dari unit kerja lain.');

            if ($bundle->status_bundel !== 'DRAFT') {
                throw new InvalidArgumentException("Bundel {$bundle->nomor_bundel} harus berstatus DRAFT untuk diajukan ke PPK. Status saat ini: {$bundle->status_bundel}.");
            }

            if ($bundle->activeItems()->count() === 0) {
                throw new InvalidArgumentException("Bundel {$bundle->nomor_bundel} tidak memiliki kuitansi aktif.");
            }

            $bundle->update([
                'status_bundel' => 'MENUNGGU_PPK',
            ]);

            return $bundle->fresh(['unitKerja', 'creator', 'activeItems.kuitansi']);
        });
    }

    /**
     * Persetujuan PPK (VERIFIKATOR) atas kelengkapan 9 dokumen Bagian A sebelum SP2D dapat dicatat.
     *
     * @param  array<int, array<string, mixed>>  $checklistBagianA
     */
    public function approveByPpk(int|string $bundleId, array $checklistBagianA, User $ppk): PengajuanSpj
    {
        if (! $ppk->isVerifierSkpdRole() && ! $ppk->hasAnyRole(['VERIFIKATOR', 'SEKMAT'])) {
            throw new InvalidArgumentException('Hanya PPK / Verifikator yang berwenang menyetujui bundel SPJ.');
        }

        return DB::transaction(function () use ($bundleId, $checklistBagianA, $ppk) {
            $bundle = PengajuanSpj::resolveOrFailByIdOrNumber($bundleId, ['activeItems.kuitansi.pajak', 'dokumen'], lockForUpdate: true);

            if ($bundle->status_bundel !== 'MENUNGGU_PPK') {
                throw new InvalidArgumentException("Bundel {$bundle->nomor_bundel} harus berstatus MENUNGGU_PPK sebelum disetujui PPK. Status saat ini: {$bundle->status_bundel}.");
            }

            $gateKey = $bundle->jenis_bundel === 'LPJ_BPP' ? 'ntpn_gate_lpj_bpp' : 'ntpn_gate_spp_gu';
            if (PengaturanKepatuhan::isEnabled($gateKey, false)) {
                $unsettledReceipts = [];
                foreach ($bundle->activeItems as $item) {
                    $kuitansi = $item->kuitansi;
                    if (! $kuitansi) {
                        continue;
                    }

                    $hasUnsettledTax = $kuitansi->pajak->contains(function ($pajak) {
                        return (float) $pajak->nominal > 0
                            && $pajak->kode_pajak !== 'BEA_METERAI'
                            && blank($pajak->ntpn);
                    });

                    if ($hasUnsettledTax) {
                        $unsettledReceipts[] = $kuitansi->nomor_kuitansi;
                    }
                }

                if (! empty($unsettledReceipts)) {
                    $list = implode(', ', array_unique($unsettledReceipts));
                    throw new InvalidArgumentException("Pengesahan PPK ditolak: kuitansi berpajak berikut belum memiliki NTPN setoran negara ({$list}).");
                }
            }

            $liveChecklist = $this->resolveChecklistForBundle($bundle);

            $checkedById = [];
            foreach ($checklistBagianA as $doc) {
                if (isset($doc['id'])) {
                    $checkedById[$doc['id']] = (bool) ($doc['checked'] ?? false);
                }
            }

            $resolvedChecklist = array_map(function (array $doc) use ($checkedById) {
                $doc['checked'] = $checkedById[$doc['id']] ?? false;

                return $doc;
            }, $liveChecklist);

            foreach ($resolvedChecklist as $requiredDoc) {
                if (! empty($requiredDoc['required'])) {
                    if (empty($requiredDoc['checked'])) {
                        throw new InvalidArgumentException("Dokumen wajib Bagian A '{$requiredDoc['name']}' belum terverifikasi oleh PPK.");
                    }

                    if (empty($requiredDoc['uploaded_file'])) {
                        throw new InvalidArgumentException("Dokumen wajib Bagian A '{$requiredDoc['name']}' belum diunggah (file atau tautan eksternal).");
                    }
                }
            }

            $bundle->update([
                'status_bundel' => 'DISETUJUI_PPK',
                'ppk_skpd_id' => $ppk->id,
                'checklist_bagian_a' => $resolvedChecklist,
            ]);

            return $bundle->fresh(['unitKerja', 'creator', 'ppk', 'activeItems.kuitansi']);
        });
    }

    /**
     * Mengembalikan bundel SPJ berstatus MENUNGGU_PPK ke DRAFT oleh PPK dengan alasan revisi.
     */
    public function rejectByPpk(int|string $bundleId, string $reason, User $ppk): PengajuanSpj
    {
        if (! $ppk->isVerifierSkpdRole() && ! $ppk->hasAnyRole(['VERIFIKATOR', 'SEKMAT'])) {
            throw new InvalidArgumentException('Hanya PPK / Verifikator yang berwenang mengembalikan bundel SPJ.');
        }

        $trimmedReason = trim($reason);
        if ($trimmedReason === '') {
            throw new InvalidArgumentException('Alasan pengembalian bundel SPJ wajib diisi.');
        }

        return DB::transaction(function () use ($bundleId, $trimmedReason, $ppk) {
            $bundle = PengajuanSpj::resolveOrFailByIdOrNumber($bundleId, ['activeItems.kuitansi'], lockForUpdate: true);

            if ($bundle->status_bundel !== 'MENUNGGU_PPK') {
                throw new InvalidArgumentException("Bundel {$bundle->nomor_bundel} harus berstatus MENUNGGU_PPK untuk dikembalikan ke DRAFT. Status saat ini: {$bundle->status_bundel}.");
            }

            $bundle->update([
                'status_bundel' => 'DRAFT',
                'ppk_skpd_id' => $ppk->id,
            ]);

            foreach ($bundle->activeItems as $item) {
                if ($item->kuitansi) {
                    $this->auditTrailService->log(
                        $item->kuitansi,
                        'BUNDLE_PPK_REJECTED',
                        'DIBUNDEL',
                        'DIBUNDEL',
                        "Bundel {$bundle->nomor_bundel} dikembalikan PPK ke DRAFT: {$trimmedReason}",
                        $ppk,
                        ['pengajuan_spj_id' => $bundle->id, 'nomor_bundel' => $bundle->nomor_bundel]
                    );
                }
            }

            return $bundle->fresh(['unitKerja', 'creator', 'ppk', 'activeItems.kuitansi']);
        });
    }

    /**
     * Mencatat nomor SP2D SIPD-RI dan memindahkan seluruh kuncian pagu kuitansi menjadi realisasi definitif.
     */
    public function recordSipdSp2d(int|string $bundleId, string $nomorSp2d, ?string $nomorSpp = null, ?string $tanggalSp2d = null, ?User $actor = null): PengajuanSpj
    {
        if ($actor && ($actor->isReadOnlyRole() || $actor->isKelurahanScoped() || ($actor->role !== 'BP' && ! $actor->hasRole('BP')))) {
            throw new InvalidArgumentException('Hanya BP Kecamatan yang berwenang mencatat nomor SP2D SIPD-RI.');
        }

        $normalizedNomorSp2d = trim($nomorSp2d);
        if ($normalizedNomorSp2d === '') {
            throw new InvalidArgumentException('Nomor SP2D SIPD-RI wajib diisi.');
        }

        return DB::transaction(function () use ($bundleId, $normalizedNomorSp2d, $nomorSpp, $tanggalSp2d, $actor) {
            $bundle = PengajuanSpj::resolveOrFailByIdOrNumber($bundleId, ['activeItems.kuitansi'], lockForUpdate: true);

            if ($bundle->status_bundel === 'SYNCED_SIPD') {
                throw new InvalidArgumentException("Bundel {$bundle->nomor_bundel} sudah berstatus SYNCED_SIPD dan tidak dapat dicatat ulang (Proteksi Anti-Double Settlement).");
            }

            if ($bundle->status_bundel !== 'DISETUJUI_PPK') {
                throw new InvalidArgumentException("Bundel {$bundle->nomor_bundel} harus berstatus DISETUJUI_PPK sebelum dapat dicatat SP2D. Status saat ini: {$bundle->status_bundel}.");
            }

            $duplicateExists = PengajuanSpj::whereRaw('LOWER(nomor_sp2d_sipd) = ?', [mb_strtolower($normalizedNomorSp2d, 'UTF-8')])
                ->where('id', '!=', $bundle->id)
                ->exists();

            if ($duplicateExists) {
                throw new InvalidArgumentException("Nomor SP2D SIPD-RI '{$normalizedNomorSp2d}' sudah tercatat pada bundel SPJ lain.");
            }

            // Agregasi total bruto dalam sen integer per (anggaran_rekening_id, bulan_anggaran)
            // dan urutkan secara numerik untuk menjaga urutan lock deterministik anti-deadlock.
            $aggregatedBuckets = [];
            foreach ($bundle->activeItems as $item) {
                $kuitansi = $item->kuitansi;
                if (! $kuitansi) {
                    continue;
                }

                $rekeningId = (int) $kuitansi->anggaran_rekening_id;
                $bulan = (int) $kuitansi->bulan_anggaran;
                $bucketKey = "{$rekeningId}:{$bulan}";

                if (! isset($aggregatedBuckets[$bucketKey])) {
                    $aggregatedBuckets[$bucketKey] = [
                        'rekening_id' => $rekeningId,
                        'bulan' => $bulan,
                        'cents' => 0,
                    ];
                }

                $aggregatedBuckets[$bucketKey]['cents'] += (int) round((float) $kuitansi->nominal_bruto * 100);
            }

            $sortedBuckets = array_values($aggregatedBuckets);
            usort($sortedBuckets, static function (array $a, array $b): int {
                return [$a['rekening_id'], $a['bulan']] <=> [$b['rekening_id'], $b['bulan']];
            });

            foreach ($sortedBuckets as $bucket) {
                if ($bucket['cents'] <= 0) {
                    continue;
                }

                // Eksekusi pemindahan kuncian pagu menjadi realisasi definitif di ledger & RAK
                $this->budgetService->settleBudget(
                    (string) $bucket['rekening_id'],
                    $bucket['bulan'],
                    $bucket['cents'] / 100
                );
            }

            $bundledKuitansiIds = $bundle->activeItems->pluck('kuitansi_id')->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            $lockedKuitansis = empty($bundledKuitansiIds)
                ? collect()
                : Kuitansi::whereIn('id', $bundledKuitansiIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

            foreach ($bundle->activeItems as $item) {
                $kuitansi = $lockedKuitansis->get((int) $item->kuitansi_id);
                if ($kuitansi) {
                    if ($kuitansi->status !== 'DIBUNDEL') {
                        throw new InvalidArgumentException("Kuitansi {$kuitansi->nomor_kuitansi} berstatus '{$kuitansi->status}', diharapkan 'DIBUNDEL'.");
                    }

                    $kuitansi->update(['status' => 'SELESAI_SP2D']);

                    $this->auditTrailService->log(
                        $kuitansi,
                        'SP2D_SETTLED',
                        'DIBUNDEL',
                        'SELESAI_SP2D',
                        "Pencairan SP2D SIPD-RI terkonfirmasi: {$normalizedNomorSp2d}",
                        $actor,
                        [
                            'nomor_sp2d' => $normalizedNomorSp2d,
                            'nomor_spp' => $nomorSpp ?? $bundle->nomor_spp_sipd,
                            'pengajuan_spj_id' => $bundle->id,
                            'realisasi_pagu' => (float) $kuitansi->nominal_bruto,
                        ]
                    );
                }
            }

            try {
                $bundle->update([
                    'status_bundel' => 'SYNCED_SIPD',
                    'nomor_sp2d_sipd' => $normalizedNomorSp2d,
                    'nomor_spp_sipd' => $nomorSpp ?? $bundle->nomor_spp_sipd,
                    'tanggal_sp2d' => $tanggalSp2d ?? now()->toDateString(),
                ]);
            } catch (QueryException $e) {
                $sqlState = $e->errorInfo[0] ?? $e->getCode();
                if (in_array((string) $sqlState, ['23000', '23505'], true)) {
                    throw new InvalidArgumentException("Nomor SP2D SIPD-RI '{$normalizedNomorSp2d}' sudah tercatat pada bundel SPJ lain.");
                }

                throw $e;
            }

            return $bundle->fresh(['unitKerja', 'creator', 'activeItems.kuitansi']);
        });
    }

    /**
     * Mengambil daftar bundel SPJ untuk dashboard/index view.
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    public function getBundles(array $filters = [], ?User $actor = null): array
    {
        $query = PengajuanSpj::with(['unitKerja', 'dokumen', 'activeItems.kuitansi.rekening', 'activeItems.kuitansi.pajak'])
            ->orderBy('created_at', 'desc');

        if ($actor && ! $actor->isSkpdWide()) {
            if ($actor->unit_kerja_id === null) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where('unit_kerja_id', $actor->unit_kerja_id);
            }
        } elseif (! empty($filters['unit_id'])) {
            $unitId = filter_var($filters['unit_id'], FILTER_VALIDATE_INT);
            $unitId !== false
                ? $query->where('unit_kerja_id', $unitId)
                : $query->whereRaw('1 = 0');
        }

        if (! empty($filters['status'])) {
            $query->where('status_bundel', $filters['status']);
        }

        if (! empty($filters['tahun_anggaran'])) {
            $query->where('tahun_anggaran', (int) $filters['tahun_anggaran']);
        }

        $limit = min(max((int) ($filters['limit'] ?? 100), 1), 250);
        $bundles = $query->limit($limit)->get();
        $preloadedConfigs = MasterDokumenBundel::query()
            ->orderBy('urutan')
            ->orderBy('id')
            ->get()
            ->groupBy('jenis_bundel');

        return $bundles->map(function (PengajuanSpj $b) use ($preloadedConfigs) {
            return [
                'id' => $b->id,
                'nomor_bundel' => $b->nomor_bundel,
                'nomor_spp' => $b->nomor_spp_sipd ?? $b->nomor_bundel,
                'jenis' => $b->jenis_bundel,
                'tahun_anggaran' => (int) $b->tahun_anggaran,
                'bulan_periode' => (int) $b->bulan_periode,
                'periode' => $this->formatPeriode((int) $b->bulan_periode, (int) $b->tahun_anggaran),
                'unit' => $b->unitKerja?->nama_unit ?? 'Unit Kerja',
                'tanggal' => $b->created_at?->format('Y-m-d'),
                'total_nominal' => (float) $b->total_bruto,
                'total_pajak' => (float) $b->total_pajak,
                'total_neto' => (float) $b->total_neto,
                'status' => $b->status_bundel,
                'nomor_sipd' => $b->nomor_sp2d_sipd ?? $b->nomor_spp_sipd ?? '-',
                'checklist_bagian_a' => $this->resolveChecklistForBundle($b, $preloadedConfigs),
                'kuitansi_list' => $b->activeItems->map(function (PengajuanSpjItem $item) {
                    $k = $item->kuitansi;

                    return [
                        'id' => $k?->nomor_kuitansi ?? (string) $item->kuitansi_id,
                        'kuitansi_id' => $item->kuitansi_id,
                        'uraian' => $k?->uraian ?? '',
                        'nominal' => (float) ($k?->nominal_bruto ?? 0),
                        'kategori' => $k?->rekening?->kategori_belanja ?? 'B.1',
                        'status' => $k?->status ?? 'VERIFIED',
                        'pajak' => $k ? $k->pajak->map(fn ($p) => [
                            'id' => $p->id,
                            'kode_pajak' => $p->kode_pajak,
                            'nama_pajak' => $p->nama_pajak,
                            'nominal' => (float) $p->nominal,
                            'kode_billing' => $p->kode_billing,
                            'ntpn' => $p->ntpn,
                            'tanggal_setor' => $p->tanggal_setor?->format('Y-m-d'),
                            'bukti_setor_path' => $p->bukti_setor_path,
                        ])->values()->all() : [],
                    ];
                })->values()->all(),
            ];
        })->toArray();
    }

    /**
     * Mengambil detail lengkap suatu bundel SPJ.
     *
     * @return array<string, mixed>
     */
    public function getBundleDetail(int|string $bundleId, ?User $actor = null): array
    {
        $bundle = PengajuanSpj::resolveOrFailByIdOrNumber($bundleId, [
            'unitKerja',
            'creator',
            'ppk',
            'dokumen',
            'activeItems.kuitansi.rekening',
            'activeItems.kuitansi.items',
            'activeItems.kuitansi.pajak',
            'activeItems.kuitansi.lampiran',
        ]);

        $this->assertCanAccessUnitBundle($actor, $bundle, 'Anda tidak berwenang mengakses detail bundel SPJ dari unit kerja lain.');

        return [
            'id' => $bundle->id,
            'nomor_bundel' => $bundle->nomor_bundel,
            'nomor_spp' => $bundle->nomor_spp_sipd ?? $bundle->nomor_bundel,
            'jenis' => $bundle->jenis_bundel,
            'unit' => $bundle->unitKerja?->nama_unit ?? 'Unit Kerja',
            'unit_kerja' => $bundle->unitKerja,
            'tanggal' => $bundle->created_at?->format('Y-m-d'),
            'total_nominal' => (float) $bundle->total_bruto,
            'total_bruto' => (float) $bundle->total_bruto,
            'total_pajak' => (float) $bundle->total_pajak,
            'total_neto' => (float) $bundle->total_neto,
            'status' => $bundle->status_bundel,
            'nomor_sipd' => $bundle->nomor_sp2d_sipd ?? $bundle->nomor_spp_sipd ?? '-',
            'nomor_sp2d_sipd' => $bundle->nomor_sp2d_sipd,
            'tanggal_sp2d' => $bundle->tanggal_sp2d?->format('Y-m-d'),
            'checklist_bagian_a' => $this->resolveChecklistForBundle($bundle),
            'items' => $bundle->activeItems,
        ];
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

    private function assertCanAccessUnitBundle(?User $actor, PengajuanSpj $bundle, string $message): void
    {
        if ($actor && ! $actor->isSkpdWide() && ($actor->unit_kerja_id === null || (int) $bundle->unit_kerja_id !== (int) $actor->unit_kerja_id)) {
            throw new ForbiddenActionException($message);
        }
    }

    private function assertCanMutateUnitBundle(?User $actor, PengajuanSpj $bundle, string $message): void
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
     * Meresolve checklist dokumen bundel: live untuk DRAFT/MENUNGGU_PPK, snapshot untuk DISETUJUI_PPK/SYNCED_SIPD.
     *
     * @return array<int, array<string, mixed>>
     */
    private function resolveChecklistForBundle(PengajuanSpj $bundle, ?Collection $preloadedConfigs = null): array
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

    /**
     * Menghasilkan nomor bundel berikutnya yang unik secara berurutan di dalam transaksi.
     */
    private function generateNextNomorBundel(string $prefix): string
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', [$prefix]);
        }

        $prefixLen = strlen($prefix);
        $maxSeq = 0;
        $existingNumbers = PengajuanSpj::query()
            ->where('nomor_bundel', 'like', "{$prefix}%")
            ->pluck('nomor_bundel');

        foreach ($existingNumbers as $nomor) {
            if (is_string($nomor) && str_starts_with($nomor, $prefix)) {
                $suffix = substr($nomor, $prefixLen);
                if (ctype_digit($suffix)) {
                    $maxSeq = max($maxSeq, (int) $suffix);
                }
            }
        }

        $nextSeq = $maxSeq + 1;

        do {
            $candidate = $prefix.str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
            $exists = PengajuanSpj::query()->where('nomor_bundel', $candidate)->exists();
            $nextSeq++;
        } while ($exists);

        return $candidate;
    }

    private function formatPeriode(int $bulan, int $tahun): string
    {
        $namaBulan = [
            1 => 'Januari',
            2 => 'Februari',
            3 => 'Maret',
            4 => 'April',
            5 => 'Mei',
            6 => 'Juni',
            7 => 'Juli',
            8 => 'Agustus',
            9 => 'September',
            10 => 'Oktober',
            11 => 'November',
            12 => 'Desember',
        ];

        return ($namaBulan[$bulan] ?? "Bulan {$bulan}").' '.$tahun;
    }
}
