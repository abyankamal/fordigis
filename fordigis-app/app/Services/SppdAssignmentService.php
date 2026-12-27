<?php

namespace App\Services;

use App\Http\Requests\StoreSppdAssignmentRequest;
use App\Models\AnggaranRekening;
use App\Models\Kuitansi;
use App\Models\SppdAssignment;
use App\Models\UnitKerja;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SppdAssignmentService
{
    public function __construct(
        protected SppdScheduleService $scheduleService
    ) {}

    public function canAccess(?User $user, SppdAssignment $assignment): bool
    {
        if (! $user) {
            return false;
        }

        if ($user->isSkpdWide()) {
            return true;
        }

        if ($user->unit_kerja_id === null || (int) $assignment->unit_kerja_id !== (int) $user->unit_kerja_id) {
            return false;
        }

        if ($user->isPptkRole()) {
            if (empty($user->assignedSubkegiatanCodes())) {
                return false;
            }

            if ($assignment->anggaran_rekening_id !== null) {
                $assignment->loadMissing('rekening.unitKerja');

                return $assignment->rekening !== null
                    && $user->canAccessRekening($assignment->rekening);
            }

            return (int) $assignment->user_id === (int) $user->id;
        }

        return true;
    }

    public function canMutate(?User $user, ?SppdAssignment $assignment = null): bool
    {
        if (! $user || $user->isReadOnlyRole() || $user->role === 'PPTK_KEL') {
            return false;
        }

        if ($user->canInputCrossUnit()) {
            return true;
        }

        if ($user->unit_kerja_id === null) {
            return false;
        }

        if ($assignment === null) {
            if ($user->role === 'PPTK_KEC') {
                return ! empty($user->assignedSubkegiatanCodes());
            }

            return true;
        }

        if ((int) $assignment->unit_kerja_id !== (int) $user->unit_kerja_id) {
            return false;
        }

        if ($user->role === 'PPTK_KEC') {
            if (empty($user->assignedSubkegiatanCodes())) {
                return false;
            }

            if ($assignment->anggaran_rekening_id !== null) {
                $assignment->loadMissing('rekening.unitKerja');

                return $assignment->rekening !== null
                    && $user->canAccessRekening($assignment->rekening);
            }

            return (int) $assignment->user_id === (int) $user->id;
        }

        return true;
    }

    /**
     * Mengambil daftar penugasan SPPD terpaginasi sesuai scoping unit kerja pengguna.
     *
     * @param  array<string, mixed>  $filters
     */
    public function listForUser(User $user, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $query = SppdAssignment::query()
            ->with(['unitKerja:id,kode_unit,nama_unit,tipe', 'kuitansi:id,nomor_kuitansi,status', 'peserta.pegawai:id,nama,nip,status_kepegawaian'])
            ->withCount('peserta');

        if (! $user->isSkpdWide()) {
            if ($user->unit_kerja_id === null) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where('unit_kerja_id', $user->unit_kerja_id);
            }
        } elseif (! empty($filters['unit_kerja_id'])) {
            $query->where('unit_kerja_id', (int) $filters['unit_kerja_id']);
        }

        if ($user->isPptkRole()) {
            $codes = $user->assignedSubkegiatanCodes();
            if (empty($codes)) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where(function (Builder $q) use ($codes, $user) {
                    $q->whereHas('rekening', fn (Builder $rq) => $rq->visibleToPptk($user, $codes))
                        ->orWhere(function (Builder $oq) use ($user) {
                            $oq->whereNull('anggaran_rekening_id')
                                ->where('user_id', $user->id);
                        });
                });
            }
        }

        if (! empty($filters['status'])) {
            $query->where('status', (string) $filters['status']);
        }

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $like = $query->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $query->where(function (Builder $q) use ($search, $like) {
                $q->where('nomor_surat_tugas', $like, "%{$search}%")
                    ->orWhere('maksud_perjalanan', $like, "%{$search}%")
                    ->orWhere('tempat_tujuan', $like, "%{$search}%")
                    ->orWhereHas('peserta.pegawai', function (Builder $pq) use ($search, $like) {
                        $pq->where('nama', $like, "%{$search}%");
                    });
            });
        }

        return $query->orderByDesc('tanggal_berangkat')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * Membuat penugasan SPPD baru (pra-berangkat) beserta peserta dan rincian biaya opsional.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(User $user, array $data): SppdAssignment
    {
        $unitKerjaId = $user->canInputCrossUnit() && ! empty($data['unit_kerja_id'])
            ? (int) $data['unit_kerja_id']
            : (int) ($user->unit_kerja_id ?? 0);

        if ($unitKerjaId <= 0) {
            throw new \InvalidArgumentException('Unit kerja pengguna belum ditentukan.');
        }

        $unitKerja = UnitKerja::findOrFail($unitKerjaId);
        $this->assertValidAssignmentRekening($unitKerja, $data['anggaran_rekening_id'] ?? null);
        $participantsPayload = $this->buildSchedulePayload($data['peserta'], $data);

        return DB::transaction(function () use ($user, $unitKerja, $data, $participantsPayload): SppdAssignment {
            $this->scheduleService->assertNoConflictsWithLock($participantsPayload, null, null, $user);

            $assignment = SppdAssignment::create([
                'unit_kerja_id' => $unitKerja->id,
                'user_id' => $user->id,
                'anggaran_rekening_id' => $data['anggaran_rekening_id'] ?? null,
                'nomor_surat_tugas' => $data['nomor_surat_tugas'] ?? null,
                'maksud_perjalanan' => trim((string) $data['maksud_perjalanan']),
                'alat_angkut' => $data['alat_angkut'] ?? null,
                'tempat_berangkat' => trim((string) $data['tempat_berangkat']),
                'tempat_tujuan' => trim((string) $data['tempat_tujuan']),
                'tanggal_berangkat' => $data['tanggal_berangkat'],
                'tanggal_kembali' => $data['tanggal_kembali'],
                'pemberi_perintah_nama' => $data['pemberi_perintah_nama'] ?? ($unitKerja->pejabat_nama ?: '-'),
                'pemberi_perintah_nip' => array_key_exists('pemberi_perintah_nip', $data)
                    ? $data['pemberi_perintah_nip']
                    : $unitKerja->pejabat_nip,
                'pemberi_perintah_jabatan' => $data['pemberi_perintah_jabatan']
                    ?? ($unitKerja->pejabat_jabatan ?: ($unitKerja->tipe === 'KELURAHAN' ? 'Lurah' : 'Camat Tarogong Kidul')),
                'dikeluarkan_di' => $data['dikeluarkan_di'] ?? 'Garut',
                'tanggal_penetapan' => $data['tanggal_penetapan'] ?? $data['tanggal_berangkat'],
                'laporan_hasil' => $data['laporan_hasil'] ?? null,
                'status' => $data['status'] ?? 'DRAFT',
            ]);

            $this->syncPeserta($assignment, $data['peserta']);

            return $assignment->load(['unitKerja', 'rekening', 'kuitansi', 'peserta.pegawai', 'peserta.biayaItems']);
        });
    }

    /**
     * Memperbarui penugasan SPPD beserta peserta & rincian biayanya.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(SppdAssignment $assignment, array $data, ?User $actor = null): SppdAssignment
    {
        $participantsPayload = $this->buildSchedulePayload($data['peserta'], $data);

        return DB::transaction(function () use ($assignment, $data, $participantsPayload, $actor): SppdAssignment {
            // Standarisasi urutan lock: kuitansi dulu (jika tertaut), baru sppd_assignments (hindari deadlock dengan ReceiptService::deleteReceipt)
            $lockedKuitansi = $assignment->kuitansi_id !== null
                ? Kuitansi::with('items')->whereKey($assignment->kuitansi_id)->lockForUpdate()->first()
                : null;

            $lockedAssignment = SppdAssignment::with(['unitKerja'])
                ->whereKey($assignment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedKuitansi === null && $lockedAssignment->kuitansi_id !== null) {
                $lockedKuitansi = Kuitansi::with('items')->whereKey($lockedAssignment->kuitansi_id)->lockForUpdate()->first();
            }

            if ($lockedAssignment->kuitansi_id === null && ($data['status'] ?? null) === 'SELESAI') {
                throw ValidationException::withMessages([
                    'status' => ['Status SELESAI hanya otomatis diberikan setelah penugasan SPPD tertaut ke Kuitansi.'],
                ]);
            }

            if ($lockedKuitansi && ! in_array($lockedKuitansi->status, ['DRAFT', 'REVISI_MAYOR'], true)) {
                throw ValidationException::withMessages([
                    'kuitansi_id' => ["Penugasan SPPD terkunci karena Kuitansi {$lockedKuitansi->nomor_kuitansi} sudah berstatus {$lockedKuitansi->status}."],
                ]);
            }

            if ($lockedKuitansi !== null && array_key_exists('anggaran_rekening_id', $data) && empty($data['anggaran_rekening_id'])) {
                throw ValidationException::withMessages([
                    'anggaran_rekening_id' => ['Penugasan SPPD yang sudah tertaut ke Kuitansi wajib memiliki rekening anggaran SPPD.'],
                ]);
            }

            if (array_key_exists('anggaran_rekening_id', $data)) {
                $this->assertValidAssignmentRekening($lockedAssignment->unitKerja, $data['anggaran_rekening_id']);
            }

            $this->scheduleService->assertNoConflictsWithLock(
                $participantsPayload,
                $lockedAssignment->kuitansi_id,
                $lockedAssignment->id,
                $actor
            );

            $lockedAssignment->update([
                'anggaran_rekening_id' => array_key_exists('anggaran_rekening_id', $data)
                    ? $data['anggaran_rekening_id']
                    : $lockedAssignment->anggaran_rekening_id,
                'nomor_surat_tugas' => array_key_exists('nomor_surat_tugas', $data)
                    ? $data['nomor_surat_tugas']
                    : $lockedAssignment->nomor_surat_tugas,
                'maksud_perjalanan' => trim((string) $data['maksud_perjalanan']),
                'alat_angkut' => array_key_exists('alat_angkut', $data) ? $data['alat_angkut'] : $lockedAssignment->alat_angkut,
                'tempat_berangkat' => trim((string) $data['tempat_berangkat']),
                'tempat_tujuan' => trim((string) $data['tempat_tujuan']),
                'tanggal_berangkat' => $data['tanggal_berangkat'],
                'tanggal_kembali' => $data['tanggal_kembali'],
                'pemberi_perintah_nama' => $data['pemberi_perintah_nama'] ?? $lockedAssignment->pemberi_perintah_nama,
                'pemberi_perintah_nip' => array_key_exists('pemberi_perintah_nip', $data)
                    ? $data['pemberi_perintah_nip']
                    : $lockedAssignment->pemberi_perintah_nip,
                'pemberi_perintah_jabatan' => $data['pemberi_perintah_jabatan'] ?? $lockedAssignment->pemberi_perintah_jabatan,
                'dikeluarkan_di' => $data['dikeluarkan_di'] ?? $lockedAssignment->dikeluarkan_di,
                'tanggal_penetapan' => $data['tanggal_penetapan'] ?? $lockedAssignment->tanggal_penetapan,
                'laporan_hasil' => array_key_exists('laporan_hasil', $data) ? $data['laporan_hasil'] : $lockedAssignment->laporan_hasil,
                'status' => $lockedAssignment->kuitansi_id !== null
                    ? 'SELESAI'
                    : ($data['status'] ?? $lockedAssignment->status),
            ]);

            $this->syncPeserta($lockedAssignment, $data['peserta']);

            if ($lockedKuitansi !== null) {
                $lockedAssignment->load(['peserta.pegawai', 'peserta.biayaItems']);
                $syncData = $this->buildKuitansiSyncData($lockedAssignment);

                if ($syncData['items'] === []) {
                    throw ValidationException::withMessages([
                        'peserta' => ['Penugasan SPPD yang sudah tertaut ke Kuitansi wajib memiliki minimal 1 rincian biaya (> Rp 0).'],
                    ]);
                }

                app(ReceiptService::class)->updateReceipt($lockedKuitansi->id, [
                    'anggaran_rekening_id' => $lockedAssignment->anggaran_rekening_id ?? $lockedKuitansi->anggaran_rekening_id,
                    'uraian' => $lockedAssignment->maksud_perjalanan,
                    'nama_penerima' => $syncData['nama_penerima'],
                    'golongan_asn' => $syncData['golongan_asn'],
                    'items' => $syncData['items'],
                    'sppd_peserta' => $syncData['sppd_peserta'],
                    'sppd_peserta_synced' => true,
                    'exclude_sppd_assignment_id' => $lockedAssignment->id,
                    'from_sppd_assignment_sync' => true,
                ], [], $actor);
            }

            return $lockedAssignment->fresh(['unitKerja', 'rekening', 'kuitansi', 'peserta.pegawai', 'peserta.biayaItems']);
        });
    }

    /**
     * Menghapus penugasan SPPD yang belum tertaut ke Kuitansi SPJ.
     */
    public function delete(SppdAssignment $assignment): void
    {
        DB::transaction(function () use ($assignment): void {
            $lockedAssignment = SppdAssignment::whereKey($assignment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedAssignment->kuitansi_id !== null) {
                throw ValidationException::withMessages([
                    'kuitansi_id' => ['Penugasan SPPD yang sudah terhubung dengan Kuitansi SPJ tidak dapat dihapus.'],
                ]);
            }

            $lockedAssignment->delete();
        });
    }

    /**
     * Mengonversi penugasan SPPD menjadi Kuitansi SPJ baru (kategori B.4) secara atomik.
     *
     * @param  array<string, mixed>  $data
     */
    public function convertToKuitansi(User $user, SppdAssignment $assignment, array $data): SppdAssignment
    {
        return DB::transaction(function () use ($user, $assignment, $data): SppdAssignment {
            $lockedAssignment = SppdAssignment::with(['unitKerja', 'peserta.pegawai', 'peserta.biayaItems'])
                ->whereKey($assignment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedAssignment->kuitansi_id !== null) {
                throw ValidationException::withMessages([
                    'kuitansi_id' => ['Penugasan SPPD ini sudah terhubung dengan Kuitansi SPJ.'],
                ]);
            }

            $rekening = AnggaranRekening::with('unitKerja')->findOrFail((int) $data['anggaran_rekening_id']);
            if (! $lockedAssignment->unitKerja || ! $this->canAssignmentUseRekening($lockedAssignment->unitKerja, $rekening)) {
                throw ValidationException::withMessages([
                    'anggaran_rekening_id' => ['Rekening belanja harus berasal dari unit kerja yang sama atau rekening SPPD Kecamatan untuk unit Kelurahan.'],
                ]);
            }

            if (! $this->scheduleService->isSppdRekening($rekening)) {
                throw ValidationException::withMessages([
                    'anggaran_rekening_id' => ['Rekening yang dipilih bukan kategori Perjalanan Dinas (B.4 / 5.1.02.04).'],
                ]);
            }

            $syncData = $this->buildKuitansiSyncData($lockedAssignment);
            if ($syncData['items'] === [] || $syncData['total_biaya'] <= 0) {
                throw ValidationException::withMessages([
                    'peserta' => ['Rincian biaya perjalanan dinas harus diisi lebih dari Rp 0 sebelum dikonversi ke Kuitansi SPJ.'],
                ]);
            }

            $receiptService = app(ReceiptService::class);
            $kuitansi = $receiptService->createDraft([
                'unit_kerja_id' => $lockedAssignment->unit_kerja_id,
                'anggaran_rekening_id' => $rekening->id,
                'bulan_anggaran' => (int) $data['bulan_anggaran'],
                'tanggal_transaksi' => $data['tanggal_transaksi'] ?? $lockedAssignment->tanggal_kembali->toDateString(),
                'uraian' => $data['uraian'] ?? $lockedAssignment->maksud_perjalanan,
                'nama_penerima' => $syncData['nama_penerima'],
                'metode_pembayaran' => $data['metode_pembayaran'] ?? 'NON_TUNAI_IBC',
                'golongan_asn' => $syncData['golongan_asn'],
                'items' => $syncData['items'],
                'sppd_peserta' => $syncData['sppd_peserta'],
                'exclude_sppd_assignment_id' => $lockedAssignment->id,
            ], [], $user);

            $lockedAssignment->update([
                'kuitansi_id' => $kuitansi->id,
                'anggaran_rekening_id' => $rekening->id,
                'status' => 'SELESAI',
            ]);

            return $lockedAssignment->fresh(['unitKerja', 'rekening', 'kuitansi.rekening', 'peserta.pegawai', 'peserta.biayaItems']);
        });
    }

    /**
     * Menautkan penugasan SPPD ke Kuitansi SPJ existing dengan guard integritas lengkap.
     */
    public function linkExistingKuitansi(SppdAssignment $assignment, int $kuitansiId, ?User $viewer = null): SppdAssignment
    {
        return DB::transaction(function () use ($assignment, $kuitansiId, $viewer): SppdAssignment {
            // Standarisasi urutan lock: kuitansi dulu, baru sppd_assignments (hindari AB-BA deadlock dengan update/deleteReceipt)
            $kuitansi = Kuitansi::with('rekening')
                ->whereKey($kuitansiId)
                ->lockForUpdate()
                ->firstOrFail();

            $lockedAssignment = SppdAssignment::with(['peserta.biayaItems'])
                ->whereKey($assignment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedAssignment->kuitansi_id !== null) {
                throw ValidationException::withMessages([
                    'kuitansi_id' => ['Penugasan SPPD ini sudah terhubung dengan Kuitansi SPJ.'],
                ]);
            }

            if ((int) $kuitansi->unit_kerja_id !== (int) $lockedAssignment->unit_kerja_id) {
                throw ValidationException::withMessages([
                    'kuitansi_id' => ['Kuitansi harus berasal dari unit kerja yang sama dengan penugasan SPPD.'],
                ]);
            }

            if (! $this->scheduleService->isSppdRekening($kuitansi->rekening)) {
                throw ValidationException::withMessages([
                    'kuitansi_id' => ['Kuitansi yang ditautkan harus menggunakan rekening Perjalanan Dinas (B.4 / 5.1.02.04).'],
                ]);
            }

            if (! in_array($kuitansi->status, ['DRAFT', 'REVISI_MAYOR'], true)) {
                throw ValidationException::withMessages([
                    'kuitansi_id' => ["Hanya Kuitansi berstatus DRAFT atau REVISI_MAYOR yang dapat ditautkan (status saat ini: {$kuitansi->status})."],
                ]);
            }

            if (SppdAssignment::where('kuitansi_id', $kuitansi->id)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages([
                    'kuitansi_id' => ['Kuitansi ini sudah tertaut ke penugasan SPPD lain.'],
                ]);
            }

            $totalBiaya = (float) $lockedAssignment->peserta->sum(fn ($p) => $p->totalBiaya());
            if ($totalBiaya > 0 && abs($totalBiaya - (float) $kuitansi->nominal_bruto) >= 0.01) {
                throw ValidationException::withMessages([
                    'kuitansi_id' => ['Total rincian biaya peserta SPPD harus sama persis dengan nominal bruto Kuitansi.'],
                ]);
            }

            $sppdPesertaPayload = $lockedAssignment->peserta->map(fn ($p) => [
                'pegawai_id' => $p->pegawai_id,
                'tanggal_berangkat' => $lockedAssignment->tanggal_berangkat->toDateString(),
                'tanggal_pulang' => $lockedAssignment->tanggal_kembali->toDateString(),
                'tujuan' => $lockedAssignment->tempat_tujuan,
            ])->values()->all();

            $outerStoredPaths = [];
            $this->scheduleService->syncParticipantsAndPhotos(
                $kuitansi,
                $sppdPesertaPayload,
                null,
                false,
                $lockedAssignment->id,
                $outerStoredPaths,
                $viewer
            );

            $lockedAssignment->update([
                'kuitansi_id' => $kuitansi->id,
                'anggaran_rekening_id' => $kuitansi->anggaran_rekening_id,
                'status' => 'SELESAI',
            ]);

            return $lockedAssignment->fresh(['unitKerja', 'rekening', 'kuitansi.rekening', 'peserta.pegawai', 'peserta.biayaItems']);
        });
    }

    /**
     * Menyusun payload sinkronisasi kuitansi (items, nama_penerima, golongan_asn, sppd_peserta) dari penugasan SPPD.
     *
     * @return array{items: array<int, array<string, mixed>>, total_biaya: float, nama_penerima: string, golongan_asn: string, sppd_peserta: array<int, array<string, mixed>>}
     */
    private function buildKuitansiSyncData(SppdAssignment $assignment): array
    {
        $items = [];
        $totalBiaya = '0.00';
        foreach ($assignment->peserta as $peserta) {
            $nama = $peserta->pegawai?->nama ?? "Peserta #{$peserta->pegawai_id}";
            foreach ($peserta->biayaItems as $biaya) {
                $nominal = (float) $biaya->nominal;
                if ($nominal <= 0) {
                    continue;
                }
                $totalBiaya = bcadd($totalBiaya, (string) $biaya->nominal, 2);
                if (bccomp($totalBiaya, StoreSppdAssignmentRequest::MAX_DECIMAL_15_2, 2) === 1) {
                    throw ValidationException::withMessages([
                        'peserta' => ['Total seluruh rincian biaya perjalanan dinas melebihi batas maksimum sistem (Rp 9.999.999.999.999,99).'],
                    ]);
                }
                $items[] = [
                    'nama_barang' => "{$nama} - {$biaya->uraian_biaya}",
                    'volume' => 1,
                    'satuan' => 'Kegiatan',
                    'harga_satuan' => $nominal,
                ];
            }
        }

        $pesertaCount = $assignment->peserta->count();
        $firstNama = $assignment->peserta->first()?->pegawai?->nama ?? 'Pelaksana SPPD';
        $namaPenerima = $pesertaCount > 1
            ? "{$firstNama} (Rombongan {$pesertaCount} Org)"
            : $firstNama;

        $sppdPesertaPayload = $assignment->peserta->map(fn ($p) => [
            'pegawai_id' => $p->pegawai_id,
            'tanggal_berangkat' => $assignment->tanggal_berangkat->toDateString(),
            'tanggal_pulang' => $assignment->tanggal_kembali->toDateString(),
            'tujuan' => $assignment->tempat_tujuan,
        ])->values()->all();

        return [
            'items' => $items,
            'total_biaya' => (float) $totalBiaya,
            'nama_penerima' => $namaPenerima,
            'golongan_asn' => $this->resolveGolonganAsn($assignment),
            'sppd_peserta' => $sppdPesertaPayload,
        ];
    }

    private function resolveGolonganAsn(SppdAssignment $assignment): string
    {
        $peserta = $assignment->peserta;
        if ($peserta->isEmpty()) {
            return 'GOLONGAN_III';
        }

        $allNonAsn = $peserta->every(fn ($p) => ($p->pegawai?->status_kepegawaian ?? 'ASN') === 'NON_ASN');
        if ($allNonAsn) {
            return 'NON_ASN';
        }

        $asnParticipant = $peserta->first(
            fn ($p) => ($p->pegawai?->status_kepegawaian ?? 'ASN') !== 'NON_ASN' && ! empty($p->pegawai?->golongan)
        ) ?? $peserta->first();

        $gol = strtoupper((string) ($asnParticipant?->pegawai?->golongan ?? ''));
        if (str_contains($gol, 'IV/')) {
            return 'GOLONGAN_IV';
        }
        if (str_contains($gol, 'III/')) {
            return 'GOLONGAN_III';
        }
        if (str_contains($gol, 'II/')) {
            return 'GOLONGAN_II';
        }
        if (str_contains($gol, 'I/')) {
            return 'GOLONGAN_I';
        }

        return 'GOLONGAN_III';
    }

    /**
     * Memeriksa apakah penugasan SPPD suatu unit kerja berhak memakai rekening tertentu.
     */
    public function canAssignmentUseRekening(UnitKerja $assignmentUnit, AnggaranRekening $rekening): bool
    {
        if ((int) $rekening->unit_kerja_id === (int) $assignmentUnit->id) {
            return true;
        }

        if ($assignmentUnit->tipe === 'KELURAHAN' && $this->scheduleService->isSppdRekening($rekening)) {
            $rekening->loadMissing('unitKerja');

            return $rekening->unitKerja?->tipe === 'KECAMATAN';
        }

        return false;
    }

    private function assertValidAssignmentRekening(?UnitKerja $assignmentUnit, mixed $rekeningId): void
    {
        if ($rekeningId === null || $rekeningId === '') {
            return;
        }

        $rekening = AnggaranRekening::with('unitKerja')->findOrFail((int) $rekeningId);
        if (! $this->scheduleService->isSppdRekening($rekening)) {
            throw ValidationException::withMessages([
                'anggaran_rekening_id' => ['Mata anggaran penugasan SPPD harus menggunakan rekening Perjalanan Dinas (B.4 / 5.1.02.04).'],
            ]);
        }

        if (! $assignmentUnit || ! $this->canAssignmentUseRekening($assignmentUnit, $rekening)) {
            throw ValidationException::withMessages([
                'anggaran_rekening_id' => ['Rekening belanja tidak tersedia untuk unit kerja penugasan SPPD ini.'],
            ]);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $peserta
     * @param  array<string, mixed>  $assignmentData
     * @return array<int, array<string, mixed>>
     */
    public function buildSchedulePayload(array $peserta, array $assignmentData): array
    {
        return array_map(fn (array $row) => [
            'pegawai_id' => (int) $row['pegawai_id'],
            'tanggal_berangkat' => $assignmentData['tanggal_berangkat'],
            'tanggal_pulang' => $assignmentData['tanggal_kembali'],
        ], $peserta);
    }

    /**
     * @param  array<int, array<string, mixed>>  $pesertaList
     */
    protected function syncPeserta(SppdAssignment $assignment, array $pesertaList): void
    {
        $existingMetaByPegawai = $assignment->peserta()
            ->get(['pegawai_id', 'pengikut', 'dibayar_semula', 'keterangan_lain'])
            ->keyBy('pegawai_id');

        $assignment->peserta()->delete();

        foreach (array_values($pesertaList) as $idx => $row) {
            $pegawaiId = (int) $row['pegawai_id'];
            $prevMeta = $existingMetaByPegawai->get($pegawaiId);

            $peserta = $assignment->peserta()->create([
                'pegawai_id' => $pegawaiId,
                'urutan' => $row['urutan'] ?? ($idx + 1),
                'nomor_spd' => $row['nomor_spd'] ?? null,
                'tingkat_biaya' => $row['tingkat_biaya'] ?? null,
                'pengikut' => array_key_exists('pengikut', $row) ? $row['pengikut'] : $prevMeta?->pengikut,
                'dibayar_semula' => array_key_exists('dibayar_semula', $row) ? $row['dibayar_semula'] : ($prevMeta?->dibayar_semula ?? 0),
                'keterangan_lain' => array_key_exists('keterangan_lain', $row) ? $row['keterangan_lain'] : $prevMeta?->keterangan_lain,
            ]);

            if (! empty($row['biaya_items']) && is_array($row['biaya_items'])) {
                foreach ($row['biaya_items'] as $biaya) {
                    $peserta->biayaItems()->create([
                        'uraian_biaya' => trim((string) $biaya['uraian_biaya']),
                        'nominal' => (float) ($biaya['nominal'] ?? 0),
                        'keterangan' => $biaya['keterangan'] ?? null,
                    ]);
                }
            }
        }
    }
}
