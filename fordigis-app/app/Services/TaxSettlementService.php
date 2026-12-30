<?php

namespace App\Services;

use App\Models\Kuitansi;
use App\Models\KuitansiPajak;
use App\Models\PengajuanSpj;
use App\Models\PengajuanSpjItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class TaxSettlementService
{
    protected AuditTrailService $auditTrailService;

    public function __construct(?AuditTrailService $auditTrailService = null)
    {
        $this->auditTrailService = $auditTrailService ?? app(AuditTrailService::class);
    }

    /**
     * Menyimpan Kode Billing, NTPN, tanggal setor, dan bukti setor per baris kuitansi_pajak secara atomik.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, string>  $allowedStatuses
     * @return array{error?: array{code: string, message: string, status: int}, pajak?: Collection<int, KuitansiPajak>}
     */
    public function recordTaxSettlement(Kuitansi $kuitansi, array $items, User $user, array $allowedStatuses): array
    {
        $requestedIds = array_values(array_unique(array_map(fn ($item) => (int) $item['kuitansi_pajak_id'], $items)));
        $newlyStoredPaths = [];
        $replacedOldPaths = [];

        try {
            $earlyError = DB::transaction(function () use ($items, $requestedIds, $kuitansi, $user, $allowedStatuses, &$newlyStoredPaths, &$replacedOldPaths): ?array {
                // Kunci bundel aktif lebih dulu (jika ada) sebelum kuitansi agar searah dengan unbundleReceipt & approveByPpk
                $activeSpjId = PengajuanSpjItem::where('kuitansi_id', $kuitansi->id)
                    ->where('status_item', 'AKTIF')
                    ->value('pengajuan_spj_id');

                if ($activeSpjId !== null) {
                    $activeBundle = PengajuanSpj::whereKey($activeSpjId)->lockForUpdate()->first();
                    if ($activeBundle && in_array($activeBundle->status_bundel, ['DISETUJUI_PPK', 'SYNCED_SIPD'], true)) {
                        return [
                            'code' => 'BUNDLE_PPK_LOCKED',
                            'message' => 'Data setoran pajak tidak dapat diubah karena bundel SPJ sudah disetujui PPK atau selesai SP2D.',
                            'status' => 422,
                        ];
                    }
                }

                $lockedKuitansi = Kuitansi::whereKey($kuitansi->id)->lockForUpdate()->firstOrFail();
                if ($lockedKuitansi->status === 'SELESAI_SP2D') {
                    return [
                        'code' => 'RECEIPT_SETTLED_LOCKED',
                        'message' => 'Kuitansi yang telah selesai SP2D tidak dapat diubah data setoran pajaknya.',
                        'status' => 422,
                    ];
                }

                if (! in_array($lockedKuitansi->status, $allowedStatuses, true)) {
                    return [
                        'code' => 'INVALID_RECEIPT_STATE',
                        'message' => 'Setoran pajak (Billing/NTPN) hanya dapat dicatat pada kuitansi aktif yang sedang diproses.',
                        'status' => 422,
                    ];
                }

                $taxRows = KuitansiPajak::where('kuitansi_id', $lockedKuitansi->id)
                    ->whereIn('id', $requestedIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id');

                foreach ($requestedIds as $pajakId) {
                    if (! $taxRows->has($pajakId)) {
                        return [
                            'code' => 'TAX_ROW_NOT_FOUND',
                            'message' => "Baris pajak ID {$pajakId} tidak ditemukan pada kuitansi ini.",
                            'status' => 422,
                        ];
                    }

                    if ($taxRows->get($pajakId)->kode_pajak === 'BEA_METERAI') {
                        return [
                            'code' => 'INVALID_TAX_TYPE',
                            'message' => 'Bea Meterai adalah pajak dokumen fisik dan tidak memiliki Kode Billing / NTPN.',
                            'status' => 422,
                        ];
                    }
                }

                // Validasi duplikat NTPN (dalam batch & lintas kuitansi) sebelum simpan file atau update DB
                $seenNormalizedNtpns = [];
                foreach ($items as $entry) {
                    $pajakId = (int) $entry['kuitansi_pajak_id'];
                    $normalizedNtpn = mb_strtolower(trim((string) $entry['ntpn']), 'UTF-8');
                    if ($normalizedNtpn === '') {
                        continue;
                    }

                    if (isset($seenNormalizedNtpns[$normalizedNtpn])) {
                        return [
                            'code' => 'DUPLICATE_NTPN',
                            'message' => "Nomor NTPN '{$entry['ntpn']}' duplikat dalam satu pengajuan setoran pajak.",
                            'status' => 422,
                        ];
                    }
                    $seenNormalizedNtpns[$normalizedNtpn] = $pajakId;

                    $existsElsewhere = KuitansiPajak::whereRaw('BTRIM(LOWER(ntpn)) = ?', [$normalizedNtpn])
                        ->where('id', '!=', $pajakId)
                        ->exists();

                    if ($existsElsewhere) {
                        return [
                            'code' => 'DUPLICATE_NTPN',
                            'message' => "Nomor NTPN '{$entry['ntpn']}' sudah digunakan pada baris setoran pajak lain.",
                            'status' => 422,
                        ];
                    }
                }

                foreach ($items as $entry) {
                    $pajak = $taxRows->get((int) $entry['kuitansi_pajak_id']);
                    $file = $entry['bukti_setor'] ?? null;
                    $buktiPath = $pajak->bukti_setor_path;

                    if ($file instanceof UploadedFile) {
                        $newPath = $file->store("tax-settlements/{$lockedKuitansi->id}", 'local');
                        $newlyStoredPaths[] = $newPath;
                        if ($buktiPath && $buktiPath !== $newPath) {
                            $replacedOldPaths[] = $buktiPath;
                        }
                        $buktiPath = $newPath;
                    }

                    $pajak->update([
                        'kode_billing' => array_key_exists('kode_billing', $entry) ? $entry['kode_billing'] : $pajak->kode_billing,
                        'ntpn' => trim((string) $entry['ntpn']),
                        'tanggal_setor' => $entry['tanggal_setor'] ?? $pajak->tanggal_setor ?? now()->toDateString(),
                        'bukti_setor_path' => $buktiPath,
                        'ntpn_updated_by' => $user->id,
                        'ntpn_updated_at' => now(),
                    ]);
                }

                $this->auditTrailService->log(
                    $lockedKuitansi,
                    'TAX_SETTLEMENT_UPDATED',
                    $lockedKuitansi->status,
                    $lockedKuitansi->status,
                    'Pembaruan Kode Billing / NTPN setoran pajak',
                    $user,
                    ['pajak_ids' => $requestedIds]
                );

                if ($replacedOldPaths !== []) {
                    $pathsToDelete = array_values(array_unique($replacedOldPaths));
                    DB::afterCommit(function () use ($pathsToDelete): void {
                        foreach ($pathsToDelete as $path) {
                            Storage::disk('local')->delete($path);
                        }
                    });
                }

                return null;
            });

            if ($earlyError !== null) {
                return ['error' => $earlyError];
            }

            return ['pajak' => $kuitansi->pajak()->orderBy('id')->get()];
        } catch (QueryException $e) {
            foreach ($newlyStoredPaths as $path) {
                Storage::disk('local')->delete($path);
            }

            $sqlState = $e->errorInfo[0] ?? $e->getCode();
            if (in_array((string) $sqlState, ['23000', '23505'], true)) {
                return [
                    'error' => [
                        'code' => 'DUPLICATE_NTPN',
                        'message' => 'Nomor NTPN sudah digunakan pada baris setoran pajak lain.',
                        'status' => 422,
                    ],
                ];
            }

            throw $e;
        } catch (Throwable $e) {
            foreach ($newlyStoredPaths as $path) {
                Storage::disk('local')->delete($path);
            }

            throw $e;
        }
    }
}
