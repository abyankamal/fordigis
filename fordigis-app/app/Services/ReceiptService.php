<?php

namespace App\Services;

use App\Contracts\BudgetReservationServiceInterface;
use App\Contracts\TaxCalculationServiceInterface;
use App\Models\AnggaranRekening;
use App\Models\Kuitansi;
use App\Models\KuitansiItem;
use App\Models\KuitansiLampiran;
use App\Models\KuitansiPajak;
use App\Models\PengajuanSpj;
use App\Models\PengajuanSpjItem;
use App\Models\SppdAssignment;
use App\Models\UnitKerja;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

class ReceiptService
{
    protected AuditTrailService $auditTrailService;

    protected SppdScheduleService $sppdService;

    protected SbmValidationService $sbmService;

    public function __construct(
        protected TaxCalculationServiceInterface $taxService,
        protected BudgetReservationServiceInterface $budgetService,
        ?AuditTrailService $auditTrailService = null,
        ?SppdScheduleService $sppdService = null,
        ?SbmValidationService $sbmService = null
    ) {
        $this->auditTrailService = $auditTrailService ?? app(AuditTrailService::class);
        $this->sppdService = $sppdService ?? app(SppdScheduleService::class);
        $this->sbmService = $sbmService ?? app(SbmValidationService::class);
    }

    /**
     * Simulasi validasi draft kuitansi & perhitungan pajak (tanpa persistensi).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function validateDraft(array $data): array
    {
        $rekeningId = (string) ($data['anggaran_rekening_id'] ?? '');
        $bulan = (int) ($data['bulan_anggaran'] ?? (int) date('n'));
        $rekening = AnggaranRekening::find($rekeningId);
        $kategori = $rekening?->kategori_belanja ?? (string) ($data['kategori_belanja'] ?? 'B1_ATK');
        $npwp = trim((string) ($data['npwp_penerima'] ?? ''));
        $hasNpwp = array_key_exists('has_npwp', $data) && $data['has_npwp'] !== null
            ? filter_var($data['has_npwp'], FILTER_VALIDATE_BOOLEAN)
            : $npwp !== '';
        $taxOptions = $this->resolveTaxOptions($data);

        // Hitung total belanja dari rincian barang
        $items = $data['items'] ?? [];
        $totalBruto = 0.0;
        foreach ($items as $item) {
            $volume = (float) ($item['volume'] ?? 0);
            $harga = (float) ($item['harga_satuan'] ?? 0);
            $totalBruto += round($volume * $harga, 2);
        }
        $totalBruto = round($totalBruto, 2);

        $tahunAnggaran = $this->resolveTahunAnggaran($data);

        // Kalkulasi Pajak
        $taxResult = $this->taxService->calculateTax($kategori, $totalBruto, [
            'has_npwp' => $hasNpwp,
            'golongan_asn' => $taxOptions['golongan_asn'],
            'is_sewa_kendaraan' => $taxOptions['is_sewa_kendaraan'],
            'is_pkp' => $taxOptions['is_pkp'],
            'tahun_anggaran' => $tahunAnggaran,
        ]);

        // Cek Pagu Anggaran
        $budgetData = $this->budgetService->getPopupAllocationData($rekeningId, $bulan);
        $sisaPagu = $budgetData['sisa_dapat_digunakan'] ?? 0.0;
        $isExceedingBudget = $totalBruto > $sisaPagu;

        // Cek Soft-Warning SBM/SSH (non-blocking)
        $sbmWarnings = $this->sbmService->checkItems(
            $kategori,
            $items,
            $tahunAnggaran
        );

        return [
            'success' => ! $isExceedingBudget,
            'total_belanja' => $totalBruto,
            'sisa_pagu_tersedia' => $sisaPagu,
            'is_exceeding_budget' => $isExceedingBudget,
            'tax_calculation' => $taxResult,
            'budget_context' => $budgetData,
            'sbm_warnings' => $sbmWarnings,
        ];
    }

    /**
     * Menyimpan draft kuitansi baru beserta item, pajak, dan berkas fisik (dengan deteksi SHA-256 instan).
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, array{file: UploadedFile, checklist_code?: string, nama_dokumen?: string}>|array<int, UploadedFile>  $attachments
     */
    public function createDraft(array $data, array $attachments = [], ?User $user = null): Kuitansi
    {
        $rekening = AnggaranRekening::with('unitKerja')->findOrFail($data['anggaran_rekening_id']);
        $targetUnitId = (int) ($data['unit_kerja_id'] ?? $rekening->unit_kerja_id);
        $this->assertValidCrossUnitRekening($targetUnitId, $rekening);
        $bulan = (int) ($data['bulan_anggaran'] ?? (int) date('n'));
        $userId = $user?->id ?? (int) ($data['user_id'] ?? 1);

        $processedAttachments = $this->prepareAttachments($attachments, $rekening->id);
        $taxOptions = $this->resolveTaxOptions($data);
        [$itemsToSave, $totalBruto, $taxCalc, $totalPajak, $nominalNeto] = $this->calculateItemsAndTaxes(
            $rekening,
            array_merge($data, $taxOptions)
        );

        $tahun = date('Y');
        $bulanStr = str_pad((string) $bulan, 2, '0', STR_PAD_LEFT);
        $prefix = "KW-{$tahun}-{$bulanStr}-";

        $isAutoNumber = blank($data['nomor_kuitansi'] ?? null);
        $maxAttempts = $isAutoNumber ? 3 : 1;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $newlyStoredPaths = [];
            try {
                return DB::transaction(function () use (
                    $prefix,
                    $rekening,
                    $userId,
                    $user,
                    $bulan,
                    $tahun,
                    $bulanStr,
                    $data,
                    $taxOptions,
                    $totalBruto,
                    $totalPajak,
                    $nominalNeto,
                    $itemsToSave,
                    $taxCalc,
                    $processedAttachments,
                    $isAutoNumber,
                    &$newlyStoredPaths
                ) {
                    $nomorKuitansi = $isAutoNumber ? $this->generateNextNomorKuitansi($prefix) : (string) $data['nomor_kuitansi'];

                    $kuitansi = Kuitansi::create([
                        'nomor_kuitansi' => $nomorKuitansi,
                        'unit_kerja_id' => $data['unit_kerja_id'] ?? $rekening->unit_kerja_id,
                        'anggaran_rekening_id' => $rekening->id,
                        'user_id' => $userId,
                        'bulan_anggaran' => $bulan,
                        'nomor_bukti_toko' => $data['nomor_bukti_toko'] ?? null,
                        'tanggal_transaksi' => $data['tanggal_transaksi'] ?? date('Y-m-d'),
                        'uraian' => $data['uraian_belanja'] ?? $data['uraian'] ?? 'Belanja Kuitansi',
                        'nama_penerima' => $data['nama_penerima'],
                        'npwp_penerima' => $data['npwp_penerima'] ?? null,
                        'metode_pembayaran' => $data['metode_pembayaran'] ?? 'NON_TUNAI_IBC',
                        'golongan_asn' => $taxOptions['golongan_asn'],
                        'is_sewa_kendaraan' => $taxOptions['is_sewa_kendaraan'],
                        'is_pkp' => $taxOptions['is_pkp'],
                        'is_cukup_kuitansi' => $this->resolveCukupKuitansiFlag($rekening, $data),
                        'nominal_bruto' => $totalBruto,
                        'total_pajak' => $totalPajak,
                        'nominal_neto' => $nominalNeto,
                        'status' => 'DRAFT',
                    ]);

                    $this->syncReceiptItemsAndTaxes($kuitansi, $itemsToSave, $taxCalc);
                    $this->storeAttachments($kuitansi, $rekening->id, $processedAttachments, $tahun, $bulanStr, $newlyStoredPaths);

                    if ($this->sppdService->isSppdRekening($rekening) && $this->hasSppdPayload($data)) {
                        $this->sppdService->syncParticipantsAndPhotos(
                            $kuitansi,
                            is_array($data['sppd_peserta'] ?? null) ? $data['sppd_peserta'] : [],
                            ($data['sppd_foto'] ?? null) instanceof UploadedFile ? $data['sppd_foto'] : null,
                            filter_var($data['sppd_foto_remove'] ?? false, FILTER_VALIDATE_BOOLEAN),
                            isset($data['exclude_sppd_assignment_id']) ? (int) $data['exclude_sppd_assignment_id'] : null,
                            $newlyStoredPaths,
                            $user
                        );
                    }

                    $this->auditTrailService->log(
                        $kuitansi,
                        'DRAFT_CREATED',
                        null,
                        'DRAFT',
                        'Pembuatan draft kuitansi belanja',
                        $user,
                        [
                            'nominal_bruto' => (float) $kuitansi->nominal_bruto,
                            'nominal_neto' => (float) $kuitansi->nominal_neto,
                            'bulan_anggaran' => $kuitansi->bulan_anggaran,
                        ]
                    );

                    return $kuitansi->load(['items', 'pajak', 'lampiran', 'rekening', 'unitKerja', 'sppdPeserta.pegawai']);
                });
            } catch (QueryException $e) {
                $this->cleanupStoredFiles($newlyStoredPaths);

                if ($this->isAutoNumberUniqueViolation($e, 'uq_rekening_file_hash')) {
                    throw ValidationException::withMessages([
                        'attachments' => 'Berkas lampiran duplikat terdeteksi pada rekening anggaran ini.',
                    ]);
                }

                if (! $isAutoNumber || $attempt >= $maxAttempts || ! $this->isAutoNumberUniqueViolation($e, 'nomor_kuitansi')) {
                    throw $e;
                }
            } catch (Throwable $e) {
                $this->cleanupStoredFiles($newlyStoredPaths);
                throw $e;
            }
        }

        throw new \RuntimeException('Gagal membuat nomor kuitansi unik setelah beberapa percobaan.');
    }

    private function isAutoNumberUniqueViolation(QueryException $e, string $column): bool
    {
        $isUniqueCode = in_array((string) $e->getCode(), ['23000', '23505'], true);
        if (! $isUniqueCode) {
            return false;
        }

        $msg = $e->getMessage();
        if (str_contains($msg, $column)) {
            return true;
        }

        return $column === 'uq_rekening_file_hash'
            && str_contains($msg, 'anggaran_rekening_id')
            && str_contains($msg, 'file_hash');
    }

    /**
     * Memperbarui kuitansi pada status DRAFT, REVISI_MINOR, atau REVISI_MAYOR.
     * Pada REVISI_MINOR, rekening anggaran, bulan anggaran, dan nominal bruto dikunci agar pagu terkunci tetap konsisten.
     *
     * @param  array<string, mixed>  $data
     * @param  array<int, array{file: UploadedFile, checklist_code?: string, nama_dokumen?: string}>|array<int, UploadedFile>  $attachments
     */
    public function updateReceipt(int|string $kuitansiId, array $data, array $attachments = [], ?User $actor = null): Kuitansi
    {
        return DB::transaction(function () use ($kuitansiId, $data, $attachments, $actor) {
            $kuitansi = Kuitansi::resolveOrFailByIdOrNumber($kuitansiId, lockForUpdate: true);

            if (! in_array($kuitansi->status, ['DRAFT', 'REVISI_MINOR', 'REVISI_MAYOR'], true)) {
                throw new InvalidArgumentException("Kuitansi dengan status '{$kuitansi->status}' tidak dapat diedit.");
            }

            $isMinorRevision = $kuitansi->status === 'REVISI_MINOR';
            $targetRekeningId = $data['anggaran_rekening_id'] ?? $kuitansi->anggaran_rekening_id;
            $targetBulan = (int) ($data['bulan_anggaran'] ?? $kuitansi->bulan_anggaran);

            if ($isMinorRevision) {
                if ((int) $targetRekeningId !== (int) $kuitansi->anggaran_rekening_id) {
                    throw ValidationException::withMessages([
                        'anggaran_rekening_id' => ['Rekening anggaran tidak dapat diubah saat status REVISI_MINOR.'],
                    ]);
                }

                if ($targetBulan !== (int) $kuitansi->bulan_anggaran) {
                    throw ValidationException::withMessages([
                        'bulan_anggaran' => ['Bulan anggaran tidak dapat diubah saat status REVISI_MINOR.'],
                    ]);
                }

                if (array_key_exists('npwp_penerima', $data)
                    && trim((string) ($data['npwp_penerima'] ?? '')) !== trim((string) ($kuitansi->npwp_penerima ?? ''))) {
                    throw ValidationException::withMessages([
                        'npwp_penerima' => ['NPWP penerima tidak dapat diubah saat status REVISI_MINOR.'],
                    ]);
                }

                if (isset($data['golongan_asn']) && $data['golongan_asn'] !== ''
                    && (string) $data['golongan_asn'] !== (string) $kuitansi->golongan_asn) {
                    throw ValidationException::withMessages([
                        'golongan_asn' => ['Golongan ASN tidak dapat diubah saat status REVISI_MINOR.'],
                    ]);
                }

                if (array_key_exists('is_sewa_kendaraan', $data) && $data['is_sewa_kendaraan'] !== null
                    && filter_var($data['is_sewa_kendaraan'], FILTER_VALIDATE_BOOLEAN) !== (bool) $kuitansi->is_sewa_kendaraan) {
                    throw ValidationException::withMessages([
                        'is_sewa_kendaraan' => ['Opsi sewa kendaraan tidak dapat diubah saat status REVISI_MINOR.'],
                    ]);
                }

                if (array_key_exists('is_pkp', $data) && $data['is_pkp'] !== null
                    && filter_var($data['is_pkp'], FILTER_VALIDATE_BOOLEAN) !== (bool) $kuitansi->is_pkp) {
                    throw ValidationException::withMessages([
                        'is_pkp' => ['Status PKP tidak dapat diubah saat status REVISI_MINOR.'],
                    ]);
                }

                if (! empty($data['tanggal_transaksi'])
                    && (int) date('Y', strtotime((string) $data['tanggal_transaksi'])) !== (int) date('Y', strtotime((string) $kuitansi->tanggal_transaksi))) {
                    throw ValidationException::withMessages([
                        'tanggal_transaksi' => ['Tahun transaksi tidak dapat diubah saat status REVISI_MINOR.'],
                    ]);
                }
            }

            $rekening = AnggaranRekening::with('unitKerja')->findOrFail($targetRekeningId);
            $kuitansi->loadMissing(['unitKerja', 'rekening']);
            $this->assertValidCrossUnitRekening((int) $kuitansi->unit_kerja_id, $rekening, $kuitansi->rekening);
            $linkedAssignment = SppdAssignment::where('kuitansi_id', $kuitansi->id)->first();
            if ($linkedAssignment !== null && empty($data['from_sppd_assignment_sync'])) {
                if ((int) $rekening->id !== (int) $kuitansi->anggaran_rekening_id) {
                    throw ValidationException::withMessages([
                        'anggaran_rekening_id' => ["Kuitansi yang tertaut ke Penugasan SPPD #{$linkedAssignment->id} tidak dapat dipindahkan rekeningnya secara langsung; ubah melalui Penugasan SPPD."],
                    ]);
                }

                $hasSppdParticipantsInput = array_key_exists('sppd_peserta', $data)
                    || filter_var($data['sppd_peserta_synced'] ?? false, FILTER_VALIDATE_BOOLEAN);

                if ($hasSppdParticipantsInput) {
                    $incomingRows = is_array($data['sppd_peserta'] ?? null) ? $data['sppd_peserta'] : [];
                    $existingSig = $kuitansi->sppdPeserta()
                        ->orderBy('id')
                        ->get(['pegawai_id', 'tanggal_berangkat', 'tanggal_pulang', 'tujuan'])
                        ->map(fn ($p) => "{$p->pegawai_id}|{$p->tanggal_berangkat?->toDateString()}|{$p->tanggal_pulang?->toDateString()}|".trim((string) ($p->tujuan ?? '')))
                        ->sort()
                        ->values()
                        ->all();

                    $incomingSig = collect($incomingRows)
                        ->map(fn ($p) => ((int) ($p['pegawai_id'] ?? 0)).'|'.($p['tanggal_berangkat'] ?? '').'|'.($p['tanggal_pulang'] ?? ($p['tanggal_berangkat'] ?? '')).'|'.trim((string) ($p['tujuan'] ?? '')))
                        ->sort()
                        ->values()
                        ->all();

                    if ($incomingSig !== $existingSig) {
                        throw ValidationException::withMessages([
                            'sppd_peserta' => ["Peserta perjalanan dinas pada Kuitansi yang tertaut ke Penugasan SPPD #{$linkedAssignment->id} harus diubah melalui Penugasan SPPD."],
                        ]);
                    }
                }

                if (isset($data['items']) && is_array($data['items'])) {
                    $incomingTotal = collect($data['items'])->sum(fn ($item) => round((float) ($item['volume'] ?? 0) * (float) ($item['harga_satuan'] ?? 0), 2));
                    if (round($incomingTotal, 2) !== round((float) $kuitansi->nominal_bruto, 2)) {
                        throw ValidationException::withMessages([
                            'items' => ["Nominal rincian biaya pada Kuitansi yang tertaut ke Penugasan SPPD #{$linkedAssignment->id} harus diubah melalui Penugasan SPPD."],
                        ]);
                    }
                }
            }
            $taxOptions = $this->resolveTaxOptions($data, $kuitansi);
            $calcPayload = array_merge($data, $taxOptions, [
                'npwp_penerima' => array_key_exists('npwp_penerima', $data) ? $data['npwp_penerima'] : $kuitansi->npwp_penerima,
                'tanggal_transaksi' => $data['tanggal_transaksi'] ?? $kuitansi->tanggal_transaksi,
            ]);
            [$itemsToSave, $totalBruto, $taxCalc, $totalPajak, $nominalNeto] = $this->calculateItemsAndTaxes($rekening, $calcPayload);

            if ($isMinorRevision && round($totalBruto, 2) !== round((float) $kuitansi->nominal_bruto, 2)) {
                throw ValidationException::withMessages([
                    'nominal_bruto' => ['Nominal bruto tidak dapat diubah saat status REVISI_MINOR karena pagu anggaran sudah terkunci.'],
                ]);
            }

            $processedAttachments = $this->prepareAttachments($attachments, $rekening->id);
            $statusLama = $kuitansi->status;

            if ((int) $rekening->id !== (int) $kuitansi->anggaran_rekening_id) {
                $existingHashes = KuitansiLampiran::where('kuitansi_id', $kuitansi->id)->pluck('file_hash');
                if ($existingHashes->isNotEmpty()) {
                    $collision = KuitansiLampiran::where('anggaran_rekening_id', $rekening->id)
                        ->whereIn('file_hash', $existingHashes)
                        ->exists();

                    if ($collision) {
                        throw ValidationException::withMessages([
                            'anggaran_rekening_id' => ['Lampiran kuitansi ini bentrok dengan bukti identik yang sudah ada pada rekening tujuan.'],
                        ]);
                    }

                    try {
                        KuitansiLampiran::where('kuitansi_id', $kuitansi->id)
                            ->update(['anggaran_rekening_id' => $rekening->id]);
                    } catch (QueryException $e) {
                        if ($this->isAutoNumberUniqueViolation($e, 'uq_rekening_file_hash')) {
                            throw ValidationException::withMessages([
                                'anggaran_rekening_id' => ['Lampiran kuitansi ini bentrok dengan bukti identik yang sudah ada pada rekening tujuan.'],
                            ]);
                        }

                        throw $e;
                    }
                }
            }

            $isCukupKuitansi = $isMinorRevision
                ? (bool) $kuitansi->is_cukup_kuitansi
                : $this->resolveCukupKuitansiFlag($rekening, $data, (bool) $kuitansi->is_cukup_kuitansi);

            if ($isMinorRevision) {
                $totalPajak = (float) $kuitansi->total_pajak;
                $nominalNeto = (float) $kuitansi->nominal_neto;
            }

            $kuitansi->update([
                'anggaran_rekening_id' => $rekening->id,
                'bulan_anggaran' => $targetBulan,
                'nomor_bukti_toko' => array_key_exists('nomor_bukti_toko', $data) ? $data['nomor_bukti_toko'] : $kuitansi->nomor_bukti_toko,
                'tanggal_transaksi' => $data['tanggal_transaksi'] ?? $kuitansi->tanggal_transaksi,
                'uraian' => $data['uraian_belanja'] ?? $data['uraian'] ?? $kuitansi->uraian,
                'nama_penerima' => $data['nama_penerima'] ?? $kuitansi->nama_penerima,
                'npwp_penerima' => array_key_exists('npwp_penerima', $data) ? $data['npwp_penerima'] : $kuitansi->npwp_penerima,
                'metode_pembayaran' => $data['metode_pembayaran'] ?? $kuitansi->metode_pembayaran,
                'golongan_asn' => $taxOptions['golongan_asn'],
                'is_sewa_kendaraan' => $taxOptions['is_sewa_kendaraan'],
                'is_pkp' => $taxOptions['is_pkp'],
                'is_cukup_kuitansi' => $isCukupKuitansi,
                'nominal_bruto' => $totalBruto,
                'total_pajak' => $totalPajak,
                'nominal_neto' => $nominalNeto,
            ]);

            $this->syncReceiptItemsAndTaxes($kuitansi, $itemsToSave, $taxCalc, $isMinorRevision);

            $tahun = date('Y');
            $bulanStr = str_pad((string) $targetBulan, 2, '0', STR_PAD_LEFT);
            $newlyStoredPaths = [];
            try {
                $this->storeAttachments($kuitansi, $rekening->id, $processedAttachments, $tahun, $bulanStr, $newlyStoredPaths);

                if ($this->sppdService->isSppdRekening($rekening)) {
                    if ($this->hasSppdPayload($data)) {
                        $this->sppdService->syncParticipantsAndPhotos(
                            $kuitansi,
                            is_array($data['sppd_peserta'] ?? null) ? $data['sppd_peserta'] : [],
                            ($data['sppd_foto'] ?? null) instanceof UploadedFile ? $data['sppd_foto'] : null,
                            filter_var($data['sppd_foto_remove'] ?? false, FILTER_VALIDATE_BOOLEAN),
                            isset($data['exclude_sppd_assignment_id']) ? (int) $data['exclude_sppd_assignment_id'] : null,
                            $newlyStoredPaths,
                            $actor
                        );
                    }
                } else {
                    $this->clearSppdDataWhenNonSppd($kuitansi);
                }

                $this->auditTrailService->log(
                    $kuitansi,
                    'RECEIPT_UPDATED',
                    $statusLama,
                    $kuitansi->status,
                    'Pembaruan data dan/atau lampiran kuitansi',
                    $actor,
                    [
                        'nominal_bruto' => (float) $kuitansi->nominal_bruto,
                        'nominal_neto' => (float) $kuitansi->nominal_neto,
                        'bulan_anggaran' => $kuitansi->bulan_anggaran,
                    ]
                );

                return $kuitansi->load(['items', 'pajak', 'lampiran', 'rekening', 'unitKerja', 'sppdPeserta.pegawai']);
            } catch (QueryException $e) {
                $this->cleanupStoredFiles($newlyStoredPaths);

                if ($this->isAutoNumberUniqueViolation($e, 'uq_rekening_file_hash')) {
                    throw ValidationException::withMessages([
                        'attachments' => 'Berkas lampiran duplikat terdeteksi pada rekening anggaran ini.',
                    ]);
                }

                throw $e;
            } catch (Throwable $e) {
                $this->cleanupStoredFiles($newlyStoredPaths);
                throw $e;
            }
        });
    }

    /**
     * Memastikan pemakaian/pemindahan rekening lintas unit hanya untuk SPPD Kelurahan -> SPPD Kecamatan.
     */
    public function assertValidCrossUnitRekening(int $unitKerjaId, AnggaranRekening $targetRekening, ?AnggaranRekening $sourceRekening = null): void
    {
        if ((int) $targetRekening->unit_kerja_id === $unitKerjaId) {
            return;
        }

        $targetRekening->loadMissing('unitKerja');
        $unitKerja = UnitKerja::find($unitKerjaId);

        $isSourceValid = $sourceRekening === null || $this->sppdService->isSppdRekening($sourceRekening);
        $isTargetValid = $this->sppdService->isSppdRekening($targetRekening);
        $isUnitDirectionValid = $unitKerja?->tipe === 'KELURAHAN'
            && $targetRekening->unitKerja?->tipe === 'KECAMATAN';

        if (! $isSourceValid || ! $isTargetValid || ! $isUnitDirectionValid) {
            throw ValidationException::withMessages([
                'anggaran_rekening_id' => ['Rekening lintas unit hanya diperbolehkan untuk kuitansi Perjalanan Dinas (SPPD / B.4) milik Kelurahan yang menggunakan rekening SPPD Kecamatan.'],
            ]);
        }
    }

    private function hasSppdPayload(array $data): bool
    {
        return array_key_exists('sppd_peserta', $data)
            || filter_var($data['sppd_peserta_synced'] ?? false, FILTER_VALIDATE_BOOLEAN)
            || ($data['sppd_foto'] ?? null) instanceof UploadedFile
            || filter_var($data['sppd_foto_remove'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    private function clearSppdDataWhenNonSppd(Kuitansi $kuitansi): void
    {
        $paths = $kuitansi->sppdPeserta()->whereNotNull('foto_path')->pluck('foto_path')->all();
        if ($kuitansi->sppd_foto_path) {
            $paths[] = $kuitansi->sppd_foto_path;
        }

        if ($kuitansi->sppdPeserta()->exists()) {
            $kuitansi->sppdPeserta()->delete();
        }

        if ($kuitansi->sppd_foto_path) {
            $kuitansi->update([
                'sppd_foto_path' => null,
                'sppd_foto_name' => null,
                'sppd_foto_size' => null,
                'sppd_foto_mime' => null,
            ]);
        }

        if (! empty($paths)) {
            DB::afterCommit(function () use ($paths) {
                foreach (array_unique($paths) as $path) {
                    if ($path && Storage::disk('local')->exists($path)) {
                        Storage::disk('local')->delete($path);
                    }
                }
            });
        }
    }

    /**
     * Menghapus satu berkas lampiran kuitansi pada status DRAFT, REVISI_MINOR, atau REVISI_MAYOR.
     */
    public function deleteAttachment(int|string $kuitansiId, int $attachmentId, ?User $actor = null): void
    {
        DB::transaction(function () use ($kuitansiId, $attachmentId, $actor) {
            $kuitansi = Kuitansi::resolveOrFailByIdOrNumber($kuitansiId, lockForUpdate: true);

            if (! in_array($kuitansi->status, ['DRAFT', 'REVISI_MINOR', 'REVISI_MAYOR'], true)) {
                throw new InvalidArgumentException("Lampiran kuitansi dengan status '{$kuitansi->status}' tidak dapat dihapus.");
            }

            $lampiran = KuitansiLampiran::where('kuitansi_id', $kuitansi->id)
                ->where('id', $attachmentId)
                ->firstOrFail();

            $filePath = $lampiran->file_path;
            $fileName = $lampiran->file_name;
            $lampiran->delete();

            $this->auditTrailService->log(
                $kuitansi,
                'ATTACHMENT_DELETED',
                $kuitansi->status,
                $kuitansi->status,
                "Menghapus lampiran '{$fileName}'",
                $actor
            );

            // Hapus file fisik hanya setelah transaksi DB commit agar rollback tidak menghilangkan bukti asli.
            DB::afterCommit(function () use ($filePath) {
                if ($filePath && Storage::disk('local')->exists($filePath)) {
                    Storage::disk('local')->delete($filePath);
                }
            });
        });
    }

    /**
     * Menghapus virgin draft kuitansi yang belum pernah masuk alur verifikasi/bundel (kepatuhan ADR-007).
     */
    public function deleteReceipt(int|string $kuitansiId, ?User $actor = null): void
    {
        DB::transaction(function () use ($kuitansiId) {
            $kuitansi = Kuitansi::resolveOrFailByIdOrNumber($kuitansiId, lockForUpdate: true);

            if ($kuitansi->status !== 'DRAFT') {
                throw new InvalidArgumentException("Hanya kuitansi berstatus DRAFT yang dapat dihapus. Status saat ini: {$kuitansi->status}.");
            }

            if ($kuitansi->spjItems()->exists() || ! empty($kuitansi->qr_token)) {
                throw new InvalidArgumentException('Kuitansi yang pernah masuk bundel SPJ atau memiliki QR Code tidak dapat dihapus.');
            }

            if (
                $kuitansi->pptk_user_id !== null
                || $kuitansi->lurah_user_id !== null
                || $kuitansi->verifikator_id !== null
                || $kuitansi->tanggal_verifikasi !== null
                || $kuitansi->tenggat_sla !== null
                || $kuitansi->checklistVerifikasi()->exists()
                || $kuitansi->pajak()->where(fn ($q) => $q->whereNotNull('ntpn')->orWhereNotNull('bukti_setor_path'))->exists()
                || $kuitansi->riwayat()->whereNotIn('action', ['DRAFT_CREATED', 'RECEIPT_UPDATED', 'ATTACHMENT_DELETED'])->exists()
            ) {
                throw new InvalidArgumentException('Kuitansi yang pernah diajukan atau diproses dalam alur verifikasi tidak dapat dihapus demi keutuhan jejak audit.');
            }

            $paths = array_merge(
                $kuitansi->lampiran()->pluck('file_path')->all(),
                $kuitansi->pajak()->whereNotNull('bukti_setor_path')->pluck('bukti_setor_path')->all(),
                $kuitansi->sppdPeserta()->whereNotNull('foto_path')->pluck('foto_path')->all(),
                $kuitansi->sppd_foto_path ? [$kuitansi->sppd_foto_path] : []
            );

            SppdAssignment::where('kuitansi_id', $kuitansi->id)
                ->lockForUpdate()
                ->get()
                ->each(function (SppdAssignment $assignment): void {
                    $assignment->update([
                        'kuitansi_id' => null,
                        'status' => filled($assignment->nomor_surat_tugas) ? 'TERBIT' : 'DRAFT',
                    ]);
                });

            $kuitansi->delete();

            $paths = array_values(array_unique(array_filter($paths)));
            if ($paths !== []) {
                DB::afterCommit(function () use ($paths): void {
                    foreach ($paths as $path) {
                        if (Storage::disk('local')->exists($path)) {
                            Storage::disk('local')->delete($path);
                        }
                    }
                });
            }
        });
    }

    /**
     * Menghasilkan nomor kuitansi berikutnya yang unik secara berurutan di dalam transaksi.
     */
    /**
     * Menyimpan Kode Billing, NTPN, tanggal setor, dan bukti setor per baris kuitansi_pajak secara atomik.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<int, string>  $allowedStatuses
     * @return array{error?: array{code: string, message: string, status: int}, kuitansi?: Kuitansi}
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
        } catch (Throwable $e) {
            foreach ($newlyStoredPaths as $path) {
                Storage::disk('local')->delete($path);
            }

            throw $e;
        }
    }

    private function generateNextNomorKuitansi(string $prefix): string
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', [$prefix]);
        }

        $prefixLen = strlen($prefix);
        $maxSeq = 0;
        $existingNumbers = Kuitansi::query()
            ->where('nomor_kuitansi', 'like', "{$prefix}%")
            ->pluck('nomor_kuitansi');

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
            $exists = Kuitansi::query()->where('nomor_kuitansi', $candidate)->exists();
            $nextSeq++;
        } while ($exists);

        return $candidate;
    }

    /**
     * Memvalidasi duplikasi SHA-256 dan menormalisasi metadata lampiran.
     *
     * @param  array<int, array{file: UploadedFile, checklist_code?: string, nama_dokumen?: string}>|array<int, UploadedFile>  $attachments
     * @return array<int, array{file: UploadedFile, hash: string, checklist_code: string, nama_dokumen: string}>
     */
    private function prepareAttachments(array $attachments, int $rekeningId): array
    {
        $processed = [];
        $seenHashes = [];

        foreach ($attachments as $att) {
            $file = ($att instanceof UploadedFile) ? $att : ($att['file'] ?? null);
            if (! $file instanceof UploadedFile) {
                continue;
            }

            $mime = (string) ($file->getMimeType() ?? '');
            if (! in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true)) {
                throw ValidationException::withMessages([
                    'lampiran' => [
                        sprintf(
                            "Format berkas '%s' (%s) tidak diizinkan. Gunakan PDF, JPG, atau PNG.",
                            $file->getClientOriginalName(),
                            $mime ?: 'unknown'
                        ),
                    ],
                ]);
            }

            $fileHash = hash_file('sha256', $file->getRealPath());

            if (isset($seenHashes[$fileHash])) {
                throw ValidationException::withMessages([
                    'lampiran' => [
                        sprintf(
                            "Berkas '%s' duplikat dengan berkas lain dalam unggahan yang sama.",
                            $file->getClientOriginalName()
                        ),
                    ],
                ]);
            }

            $exists = KuitansiLampiran::where('anggaran_rekening_id', $rekeningId)
                ->where('file_hash', $fileHash)
                ->exists();

            if ($exists) {
                throw ValidationException::withMessages([
                    'lampiran' => [
                        sprintf(
                            "Nota atau bukti fisik identik ('%s') telah diunggah sebelumnya pada rekening anggaran ini. Sistem menolak duplikasi bukti transaksi.",
                            $file->getClientOriginalName()
                        ),
                    ],
                ]);
            }

            $seenHashes[$fileHash] = true;

            $processed[] = [
                'file' => $file,
                'hash' => $fileHash,
                'checklist_code' => is_array($att) ? ($att['checklist_code'] ?? 'B.1.4') : 'B.1.4',
                'nama_dokumen' => is_array($att) ? ($att['nama_dokumen'] ?? $file->getClientOriginalName()) : $file->getClientOriginalName(),
            ];
        }

        return $processed;
    }

    /**
     * Menghitung rincian item, total bruto, dan potongan pajak sesuai kategori rekening.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: array<int, array<string, mixed>>, 1: float, 2: array<string, mixed>, 3: float, 4: float}
     */
    private function calculateItemsAndTaxes(AnggaranRekening $rekening, array $data): array
    {
        $itemsData = $data['items'] ?? [];
        if (empty($itemsData)) {
            throw new InvalidArgumentException('Kuitansi wajib memiliki minimal 1 rincian barang/jasa.');
        }

        $totalBrutoCents = 0;
        $itemsToSave = [];
        foreach ($itemsData as $item) {
            $volume = round((float) ($item['volume'] ?? 0), 2);
            $harga = round((float) ($item['harga_satuan'] ?? 0), 2);
            $totalHarga = round($volume * $harga, 2);

            if ($totalHarga > 9999999999999.99) {
                throw ValidationException::withMessages([
                    'items' => ['Total harga per rincian item melebihi batas maksimum sistem (DECIMAL 15,2).'],
                ]);
            }

            $totalBrutoCents += (int) round($totalHarga * 100);

            $itemsToSave[] = [
                'nama_barang' => $item['nama_barang'],
                'volume' => $volume,
                'satuan' => $item['satuan'] ?? 'Unit',
                'harga_satuan' => $harga,
                'total_harga' => $totalHarga,
            ];
        }

        $totalBruto = $totalBrutoCents / 100;
        if ($totalBruto > 9999999999999.99) {
            throw ValidationException::withMessages([
                'items' => ['Total nominal bruto kuitansi melebihi batas maksimum sistem (DECIMAL 15,2).'],
            ]);
        }

        $kategori = $rekening->kategori_belanja ?? 'B1_ATK';
        $npwp = trim((string) ($data['npwp_penerima'] ?? ''));
        if (filter_var($data['has_npwp'] ?? false, FILTER_VALIDATE_BOOLEAN) && $npwp === '') {
            throw ValidationException::withMessages([
                'npwp_penerima' => ['Nomor NPWP penerima wajib diisi apabila opsi ber-NPWP dipilih.'],
            ]);
        }
        $hasNpwp = array_key_exists('has_npwp', $data) && $data['has_npwp'] !== null
            ? filter_var($data['has_npwp'], FILTER_VALIDATE_BOOLEAN) && $npwp !== ''
            : $npwp !== '';
        $taxOptions = $this->resolveTaxOptions($data);
        $tahunAnggaran = $this->resolveTahunAnggaran($data);

        $taxCalc = $this->taxService->calculateTax($kategori, $totalBruto, [
            'has_npwp' => $hasNpwp,
            'golongan_asn' => $taxOptions['golongan_asn'],
            'is_sewa_kendaraan' => $taxOptions['is_sewa_kendaraan'],
            'is_pkp' => $taxOptions['is_pkp'],
            'tahun_anggaran' => $tahunAnggaran,
        ]);

        if (! $this->taxService->validateTaxCompliance($totalBruto, $taxCalc, $tahunAnggaran)) {
            throw new InvalidArgumentException('Perhitungan pajak kuitansi tidak memenuhi validasi kepatuhan pajak (Bruto != Neto + Total Pajak).');
        }

        $totalPajak = (float) $taxCalc['total_pajak'];
        $nominalNeto = $totalBruto - $totalPajak;

        return [$itemsToSave, $totalBruto, $taxCalc, $totalPajak, $nominalNeto];
    }

    /**
     * Menentukan opsi pajak yang persisten dengan mempertahankan nilai lama pada pembaruan parsial.
     *
     * @param  array<string, mixed>  $data
     * @return array{golongan_asn: string, is_sewa_kendaraan: bool, is_pkp: bool}
     */
    private function resolveTaxOptions(array $data, ?Kuitansi $existing = null): array
    {
        return [
            'golongan_asn' => isset($data['golongan_asn']) && $data['golongan_asn'] !== ''
                ? (string) $data['golongan_asn']
                : ($existing?->golongan_asn ?? 'GOLONGAN_III'),
            'is_sewa_kendaraan' => array_key_exists('is_sewa_kendaraan', $data) && $data['is_sewa_kendaraan'] !== null
                ? filter_var($data['is_sewa_kendaraan'], FILTER_VALIDATE_BOOLEAN)
                : (bool) ($existing?->is_sewa_kendaraan ?? false),
            'is_pkp' => array_key_exists('is_pkp', $data) && $data['is_pkp'] !== null
                ? filter_var($data['is_pkp'], FILTER_VALIDATE_BOOLEAN)
                : (bool) ($existing?->is_pkp ?? true),
        ];
    }

    /**
     * Memvalidasi dan menentukan flag mode Belanja Rutin / Cukup Kuitansi (hanya B.1, B.2, B.5).
     *
     * @param  array<string, mixed>  $data
     */
    protected function resolveCukupKuitansiFlag(AnggaranRekening $rekening, array $data, bool $default = false): bool
    {
        $flag = array_key_exists('is_cukup_kuitansi', $data) && $data['is_cukup_kuitansi'] !== null
            ? filter_var($data['is_cukup_kuitansi'], FILTER_VALIDATE_BOOLEAN)
            : $default;

        if (! $flag) {
            return false;
        }

        $raw = strtoupper(trim((string) $rekening->kategori_belanja));
        $normalized = match (true) {
            str_starts_with($raw, 'B1'), str_starts_with($raw, 'B.1') => 'B.1',
            str_starts_with($raw, 'B2'), str_starts_with($raw, 'B.2') => 'B.2',
            str_starts_with($raw, 'B5'), str_starts_with($raw, 'B.5') => 'B.5',
            default => $raw,
        };

        if (! in_array($normalized, ['B.1', 'B.2', 'B.5'], true)) {
            throw new InvalidArgumentException("Mode Belanja Rutin / Cukup Kuitansi hanya didukung untuk kategori B.1, B.2, dan B.5 (diterima: {$rekening->kategori_belanja}).");
        }

        return true;
    }

    /**
     * Menentukan tahun anggaran efektif dari input eksplisit, tanggal transaksi, atau tahun berjalan.
     *
     * @param  array<string, mixed>  $data
     */
    private function resolveTahunAnggaran(array $data): int
    {
        if (! empty($data['tahun_anggaran'])) {
            return (int) $data['tahun_anggaran'];
        }

        if (! empty($data['tanggal_transaksi'])) {
            if ($data['tanggal_transaksi'] instanceof \DateTimeInterface) {
                return (int) $data['tanggal_transaksi']->format('Y');
            }

            $timestamp = strtotime((string) $data['tanggal_transaksi']);
            if ($timestamp !== false) {
                return (int) date('Y', $timestamp);
            }
        }

        return (int) date('Y');
    }

    /**
     * Menyinkronkan ulang rincian barang dan potongan pajak kuitansi.
     *
     * @param  array<int, array<string, mixed>>  $itemsToSave
     * @param  array<string, mixed>  $taxCalc
     */
    private function syncReceiptItemsAndTaxes(Kuitansi $kuitansi, array $itemsToSave, array $taxCalc, bool $preserveTaxes = false): void
    {
        $kuitansi->items()->delete();
        foreach ($itemsToSave as $item) {
            $item['kuitansi_id'] = $kuitansi->id;
            KuitansiItem::create($item);
        }

        if ($preserveTaxes) {
            return;
        }

        $existingTaxes = $kuitansi->pajak()->get()->keyBy('kode_pajak');
        $keptPaths = [];

        $kuitansi->pajak()->delete();
        foreach ($taxCalc['rincian_pajak'] as $rp) {
            $old = $existingTaxes->get($rp['kode_pajak']);
            $preserveSettlement = $old !== null
                && round((float) $old->nominal, 2) === round((float) $rp['nominal'], 2);

            $payload = [
                'kuitansi_id' => $kuitansi->id,
                'kode_pajak' => $rp['kode_pajak'],
                'nama_pajak' => $rp['nama_pajak'],
                'tarif' => $rp['tarif'],
                'tipe_tarif' => $rp['tipe_tarif'],
                'dpp' => $rp['dpp'] ?? $taxCalc['dpp'],
                'nominal' => $rp['nominal'],
            ];

            if ($preserveSettlement) {
                $payload['kode_billing'] = $old->kode_billing;
                $payload['ntpn'] = $old->ntpn;
                $payload['tanggal_setor'] = $old->tanggal_setor;
                $payload['bukti_setor_path'] = $old->bukti_setor_path;
                $payload['ntpn_updated_by'] = $old->ntpn_updated_by;
                $payload['ntpn_updated_at'] = $old->ntpn_updated_at;

                if ($old->bukti_setor_path) {
                    $keptPaths[] = $old->bukti_setor_path;
                }
            }

            KuitansiPajak::create($payload);
        }

        $orphanedPaths = $existingTaxes
            ->pluck('bukti_setor_path')
            ->filter()
            ->reject(fn (string $path) => in_array($path, $keptPaths, true))
            ->values()
            ->all();

        if ($orphanedPaths !== []) {
            DB::afterCommit(function () use ($orphanedPaths): void {
                foreach ($orphanedPaths as $path) {
                    Storage::disk('local')->delete($path);
                }
            });
        }
    }

    /**
     * Menyimpan berkas lampiran ke private storage dan mencatat metadata KuitansiLampiran.
     *
     * @param  array<int, array{file: UploadedFile, hash: string, checklist_code: string, nama_dokumen: string}>  $processedAttachments
     */
    private function storeAttachments(Kuitansi $kuitansi, int $rekeningId, array $processedAttachments, string $tahun, string $bulanStr, array &$newlyStoredPaths = []): void
    {
        foreach ($processedAttachments as $att) {
            /** @var UploadedFile $uploadedFile */
            $uploadedFile = $att['file'];
            $path = $uploadedFile->store("receipts/{$tahun}/{$bulanStr}", 'local');
            $newlyStoredPaths[] = $path;

            KuitansiLampiran::create([
                'kuitansi_id' => $kuitansi->id,
                'anggaran_rekening_id' => $rekeningId,
                'checklist_code' => $att['checklist_code'],
                'nama_dokumen' => $att['nama_dokumen'],
                'file_path' => $path,
                'file_name' => $uploadedFile->getClientOriginalName(),
                'file_size' => $uploadedFile->getSize(),
                'mime_type' => $uploadedFile->getMimeType() ?? 'application/octet-stream',
                'file_hash' => $att['hash'],
            ]);
        }
    }

    /**
     * @param  list<string>  $paths
     */
    private function cleanupStoredFiles(array $paths): void
    {
        foreach ($paths as $path) {
            Storage::disk('local')->delete($path);
        }
    }
}
