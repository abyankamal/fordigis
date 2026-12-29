<?php

namespace App\Services;

use App\Contracts\BudgetReservationServiceInterface;
use App\Models\Kuitansi;
use App\Models\PengajuanSpj;
use App\Models\PengajuanSpjItem;
use App\Models\PengaturanKepatuhan;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SettlementService
{
    protected AuditTrailService $auditTrailService;

    protected BundleDocumentService $bundleDocumentService;

    public function __construct(
        protected BudgetReservationServiceInterface $budgetService,
        ?AuditTrailService $auditTrailService = null,
        ?BundleDocumentService $bundleDocumentService = null
    ) {
        $this->auditTrailService = $auditTrailService ?? app(AuditTrailService::class);
        $this->bundleDocumentService = $bundleDocumentService ?? app(BundleDocumentService::class);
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
                        : Kuitansi::with('rekening')
                            ->where(function ($q) use ($numericIds, $nomorList) {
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

                        if (! $r->rekening) {
                            throw new InvalidArgumentException(
                                "Kuitansi {$r->nomor_kuitansi} tidak memiliki rekening anggaran yang valid."
                            );
                        }

                        if ((int) $r->rekening->tahun_anggaran !== $tahun) {
                            throw new InvalidArgumentException(
                                "Kuitansi {$r->nomor_kuitansi} berasal dari tahun anggaran {$r->rekening->tahun_anggaran}, tidak sesuai dengan tahun bundel {$tahun}."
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
                        'checklist_bagian_a' => $data['checklist_bagian_a'] ?? $this->bundleDocumentService->defaultChecklistBagianA(),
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

            $this->bundleDocumentService->assertCanMutateUnitBundle($actor, $bundle, 'Anda tidak berwenang mengeluarkan kuitansi dari bundel unit lain.');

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

            $this->bundleDocumentService->assertCanMutateUnitBundle($actor, $bundle, 'Anda tidak berwenang mengajukan bundel SPJ dari unit kerja lain.');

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

            $liveChecklist = $this->bundleDocumentService->resolveChecklistForBundle($bundle);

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
        $preloadedConfigs = $this->bundleDocumentService->preloadConfigsByJenis();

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
                'checklist_bagian_a' => $this->bundleDocumentService->resolveChecklistForBundle($b, $preloadedConfigs),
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

        $this->bundleDocumentService->assertCanAccessUnitBundle($actor, $bundle, 'Anda tidak berwenang mengakses detail bundel SPJ dari unit kerja lain.');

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
            'checklist_bagian_a' => $this->bundleDocumentService->resolveChecklistForBundle($bundle),
            'items' => $bundle->activeItems,
        ];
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
