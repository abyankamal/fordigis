<?php

namespace App\Services;

use App\Models\AnggaranRekening;
use App\Models\KuitansiSppdPeserta;
use App\Models\UnitKerja;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class SppdReportService
{
    /**
     * Membangun query laporan rekap SPPD berdasarkan filter dan scoping RBAC pengguna.
     *
     * @param  array<string, mixed>  $filters
     */
    public function buildFilteredQuery(User $user, array $filters = []): Builder
    {
        $query = KuitansiSppdPeserta::query()
            ->with([
                'pegawai.unitKerja:id,kode_unit,nama_unit',
                'kuitansi.rekening:id,unit_kerja_id,kode_sub_kegiatan,nama_sub_kegiatan,kode_rekening,nama_rekening,kategori_belanja',
                'kuitansi.unitKerja:id,kode_unit,nama_unit',
            ]);

        $this->applyRoleScoping($query, $user);

        $isPgsql = $query->getConnection()->getDriverName() === 'pgsql';

        // Filter Rentang Tanggal (semantik overlap terhadap tanggal berangkat - pulang)
        if (! empty($filters['tanggal_dari'])) {
            $isPgsql
                ? $query->where('tanggal_pulang', '>=', $filters['tanggal_dari'])
                : $query->whereDate('tanggal_pulang', '>=', $filters['tanggal_dari']);
        }
        if (! empty($filters['tanggal_sampai'])) {
            $isPgsql
                ? $query->where('tanggal_berangkat', '<=', $filters['tanggal_sampai'])
                : $query->whereDate('tanggal_berangkat', '<=', $filters['tanggal_sampai']);
        }

        // Filter Pegawai
        if (! empty($filters['pegawai_id'])) {
            $query->where('pegawai_id', (int) $filters['pegawai_id']);
        }

        $filterUnitId = ($user->isSkpdWide() && ! empty($filters['unit_kerja_id'])) ? (int) $filters['unit_kerja_id'] : null;
        $filterKodeSub = ! empty($filters['kode_sub_kegiatan']) ? (string) $filters['kode_sub_kegiatan'] : null;
        $filterStatus = ! empty($filters['status']) ? (string) $filters['status'] : null;

        if ($filterUnitId !== null || $filterKodeSub !== null || $filterStatus !== null) {
            $query->whereHas('kuitansi', function (Builder $q) use ($filterUnitId, $filterKodeSub, $filterStatus) {
                if ($filterUnitId !== null) {
                    $q->where('unit_kerja_id', $filterUnitId);
                }
                if ($filterStatus !== null) {
                    $q->where('status', $filterStatus);
                }
                if ($filterKodeSub !== null) {
                    $q->whereHas('rekening', fn (Builder $rq) => $rq->where('kode_sub_kegiatan', $filterKodeSub));
                }
            });
        }

        // Pencarian Teks (Nama Pegawai, NIP, Nomor Kuitansi, Tujuan)
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $normalizedNip = str_replace([' ', '-'], '', $search);
            $query->where(function (Builder $q) use ($search, $normalizedNip) {
                $likeOperator = $q->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
                $q->where('tujuan', $likeOperator, "%{$search}%")
                    ->orWhereHas('pegawai', function (Builder $pq) use ($likeOperator, $search, $normalizedNip) {
                        $pq->where('nama', $likeOperator, "%{$search}%")
                            ->orWhere('nip', $likeOperator, "%{$normalizedNip}%");
                    })
                    ->orWhereHas('kuitansi', function (Builder $kq) use ($likeOperator, $search) {
                        $kq->where('nomor_kuitansi', $likeOperator, "%{$search}%");
                    });
            });
        }

        return $query;
    }

    /**
     * Mengambil data rekap laporan SPPD terpaginasi.
     *
     * @param  array<string, mixed>  $filters
     */
    public function getPaginatedReport(User $user, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $paginator = $this->buildFilteredQuery($user, $filters)
            ->orderByDesc('tanggal_berangkat')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        $paginator->getCollection()->transform(function (KuitansiSppdPeserta $item) {
            $durasi = ($item->tanggal_berangkat && $item->tanggal_pulang)
                ? (int) $item->tanggal_berangkat->diffInDays($item->tanggal_pulang, true) + 1
                : 1;

            return [
                'id' => $item->id,
                'kuitansi_id' => $item->kuitansi_id,
                'nomor_kuitansi' => $item->kuitansi?->nomor_kuitansi,
                'status_kuitansi' => $item->kuitansi?->status,
                'pegawai_id' => $item->pegawai_id,
                'nip' => $item->pegawai?->nip,
                'nama_pegawai' => $item->pegawai?->nama,
                'jabatan' => $item->pegawai?->jabatan,
                'golongan' => $item->pegawai?->golongan,
                'unit_kerja' => $item->kuitansi?->unitKerja?->nama_unit ?? '-',
                'kode_sub_kegiatan' => $item->kuitansi?->rekening?->kode_sub_kegiatan ?? '-',
                'nama_sub_kegiatan' => $item->kuitansi?->rekening?->nama_sub_kegiatan ?? '-',
                'tanggal_berangkat' => $item->tanggal_berangkat?->format('Y-m-d'),
                'tanggal_pulang' => $item->tanggal_pulang?->format('Y-m-d'),
                'durasi_hari' => $durasi,
                'tujuan' => $item->tujuan,
                'foto_url' => $item->foto_url,
                'effective_foto_url' => $item->foto_url ?? $item->kuitansi?->sppd_foto_url,
            ];
        });

        return $paginator;
    }

    /**
     * Menghitung ringkasan KPI laporan SPPD secara portabel lintas driver database.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, int>
     */
    public function getSummaryKpi(User $user, array $filters = []): array
    {
        $baseQuery = $this->buildFilteredQuery($user, $filters)->setEagerLoads([]);
        $driver = $baseQuery->getConnection()->getDriverName();

        $daysExpr = $driver === 'pgsql'
            ? 'ABS(kuitansi_sppd_peserta.tanggal_pulang::date - kuitansi_sppd_peserta.tanggal_berangkat::date) + 1'
            : 'CAST(ABS(julianday(kuitansi_sppd_peserta.tanggal_pulang) - julianday(kuitansi_sppd_peserta.tanggal_berangkat)) AS INTEGER) + 1';

        $agg = (clone $baseQuery)
            ->leftJoin('kuitansi as k_kpi', 'k_kpi.id', '=', 'kuitansi_sppd_peserta.kuitansi_id')
            ->toBase()
            ->selectRaw("
                COUNT(*) as total_perjalanan,
                COUNT(DISTINCT kuitansi_sppd_peserta.pegawai_id) as total_pegawai_unik,
                COALESCE(SUM(CASE WHEN kuitansi_sppd_peserta.tanggal_berangkat IS NOT NULL AND kuitansi_sppd_peserta.tanggal_pulang IS NOT NULL THEN {$daysExpr} ELSE 1 END), 0) as total_hari_orang,
                COALESCE(SUM(CASE WHEN (kuitansi_sppd_peserta.foto_path IS NULL OR TRIM(kuitansi_sppd_peserta.foto_path) = '') AND (k_kpi.sppd_foto_path IS NULL OR TRIM(k_kpi.sppd_foto_path) = '') THEN 1 ELSE 0 END), 0) as belum_ada_foto
            ")
            ->first();

        return [
            'total_perjalanan' => (int) ($agg->total_perjalanan ?? 0),
            'total_pegawai_unik' => (int) ($agg->total_pegawai_unik ?? 0),
            'total_hari_orang' => (int) ($agg->total_hari_orang ?? 0),
            'belum_ada_foto' => (int) ($agg->belum_ada_foto ?? 0),
        ];
    }

    /**
     * Mengambil daftar Sub Kegiatan SPPD untuk opsi filter sesuai scoping role.
     *
     * @return array<int, array{unit_kerja_id: int, kode_sub_kegiatan: string, nama_sub_kegiatan: string}>
     */
    public function getSubKegiatanOptions(User $user): array
    {
        $query = AnggaranRekening::query()
            ->select('unit_kerja_id', 'kode_sub_kegiatan', DB::raw('MIN(nama_sub_kegiatan) as nama_sub_kegiatan'))
            ->sppd();

        if (! $user->isSkpdWide()) {
            if ($user->unit_kerja_id === null) {
                return [];
            }

            $user->loadMissing('unitKerja');
            $unitIds = [(int) $user->unit_kerja_id];
            if ($user->unitKerja?->tipe === 'KELURAHAN') {
                $kecamatanIds = UnitKerja::where('tipe', 'KECAMATAN')->pluck('id')->map(fn ($id) => (int) $id)->all();
                $unitIds = array_values(array_unique(array_merge($unitIds, $kecamatanIds)));
            }

            $query->whereIn('unit_kerja_id', $unitIds);

            if ($user->isPptkRole() || $user->hasAnyRole(['PPTK_KEC', 'PPTK_KEL'])) {
                $assignedCodes = $user->assignedSubkegiatanCodes();
                if (empty($assignedCodes)) {
                    $query->whereRaw('1 = 0');
                } else {
                    $query->visibleToPptk($user, $assignedCodes);
                }
            }
        }

        return $query
            ->groupBy('unit_kerja_id', 'kode_sub_kegiatan')
            ->orderBy('kode_sub_kegiatan')
            ->get()
            ->map(fn ($row) => [
                'unit_kerja_id' => (int) $row->unit_kerja_id,
                'kode_sub_kegiatan' => (string) $row->kode_sub_kegiatan,
                'nama_sub_kegiatan' => (string) $row->nama_sub_kegiatan,
            ])
            ->values()
            ->all();
    }

    /**
     * Menerapkan scoping akses pada kuitansi.unit_kerja_id agar selaras dengan canAccessReceipt().
     */
    protected function applyRoleScoping(Builder $query, User $user): void
    {
        if ($user->isSkpdWide()) {
            return;
        }

        if ($user->unit_kerja_id === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $unitId = (int) $user->unit_kerja_id;

        if ($user->isPptkRole() || $user->hasAnyRole(['PPTK_KEC', 'PPTK_KEL'])) {
            $assignedCodes = $user->assignedSubkegiatanCodes();
            if (empty($assignedCodes)) {
                $query->whereRaw('1 = 0');

                return;
            }

            $query->whereHas('kuitansi', function (Builder $q) use ($unitId, $user, $assignedCodes) {
                $q->where('unit_kerja_id', $unitId);
                $q->whereHas('rekening', fn (Builder $rq) => $rq->visibleToPptk($user, $assignedCodes));
            });

            return;
        }

        $query->whereHas('kuitansi', function (Builder $q) use ($unitId) {
            $q->where('unit_kerja_id', $unitId);
        });
    }
}
