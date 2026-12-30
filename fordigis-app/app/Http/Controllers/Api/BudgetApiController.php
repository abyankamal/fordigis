<?php

namespace App\Http\Controllers\Api;

use App\Contracts\BudgetReservationServiceInterface;
use App\Exceptions\PaguOverlimitException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponseTrait;
use App\Models\AnggaranKasBulanan;
use App\Models\AnggaranRekening;
use App\Models\Kuitansi;
use App\Models\KuitansiRiwayat;
use App\Models\UnitKerja;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class BudgetApiController extends Controller
{
    use ApiResponseTrait;

    public function __construct(
        protected BudgetReservationServiceInterface $budgetService
    ) {}

    /**
     * Endpoint ringkasan anggaran untuk Dashboard.vue (budgetService.getDashboardSummary)
     */
    public function summary(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tahun_anggaran' => ['nullable', 'integer', 'between:2020,2100'],
        ]);

        $user = $request->user();
        $tahunAnggaran = isset($validated['tahun_anggaran'])
            ? (int) $validated['tahun_anggaran']
            : (int) date('Y');
        $isScopedToOwnUnit = $user && ! $user->isSkpdWide();
        $targetUnitId = $isScopedToOwnUnit ? $user->unit_kerja_id : null;
        $isPptk = $user && ($user->isPptkRole() || $user->hasAnyRole(['PPTK_KEC', 'PPTK_KEL']));
        $assignedSubkegiatanCodes = $isPptk ? $user->assignedSubkegiatanCodes() : [];
        $filterByAssignedSubkegiatan = $isPptk;
        $hasEmptyPptkAssignments = $isPptk && $assignedSubkegiatanCodes === [];

        // 0. Base Queries scoped by Tahun Anggaran, Unit & Subkegiatan PPTK bila non-SKPD-wide
        $rekeningQuery = AnggaranRekening::query()->where('tahun_anggaran', $tahunAnggaran);
        if ($isScopedToOwnUnit) {
            $rekeningQuery->where('unit_kerja_id', $targetUnitId);
        }
        if ($hasEmptyPptkAssignments) {
            $rekeningQuery->whereRaw('1 = 0');
        } elseif ($filterByAssignedSubkegiatan) {
            $rekeningQuery->whereIn('kode_sub_kegiatan', $assignedSubkegiatanCodes);
        }
        $rekeningIds = $rekeningQuery->pluck('id');

        $totalPagu = (float) (clone $rekeningQuery)->sum('pagu_perubahan');

        $kasQuery = AnggaranKasBulanan::query()->whereIn('anggaran_rekening_id', $rekeningIds);
        $kasTotals = (clone $kasQuery)
            ->selectRaw('COALESCE(SUM(terkunci_bulan), 0) as total_terkunci, COALESCE(SUM(realisasi_bulan), 0) as total_realisasi')
            ->first();
        $totalTerkunci = (float) ($kasTotals?->total_terkunci ?? 0);
        $totalRealisasi = (float) ($kasTotals?->total_realisasi ?? 0);
        $sisaPagu = max(0.0, $totalPagu - $totalTerkunci - $totalRealisasi);
        $persentaseRealisasi = $totalPagu > 0 ? round(($totalRealisasi / $totalPagu) * 100, 2) : 0;

        $kuitansiQuery = Kuitansi::query()
            ->whereHas('rekening', fn ($q) => $q->where('tahun_anggaran', $tahunAnggaran));
        if ($isScopedToOwnUnit) {
            $kuitansiQuery->where('unit_kerja_id', $targetUnitId);
        }
        if ($hasEmptyPptkAssignments) {
            $kuitansiQuery->whereRaw('1 = 0');
        } elseif ($filterByAssignedSubkegiatan) {
            $kuitansiQuery->whereHas('rekening', fn ($q) => $q->visibleToPptk($user, $assignedSubkegiatanCodes));
        }

        $statusCounts = (clone $kuitansiQuery)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $pendingPptkCount = (int) ($statusCounts['MENUNGGU_PPTK'] ?? 0);
        $pendingVerificationCount = (int) ($statusCounts['MENUNGGU_VERIFIKASI'] ?? 0);
        $revisiMinorCount = (int) ($statusCounts['REVISI_MINOR'] ?? 0);
        $revisiMayorCount = (int) ($statusCounts['REVISI_MAYOR'] ?? 0);
        $activeRevisionsCount = $revisiMinorCount + $revisiMayorCount;
        $verifiedCount = (int) ($statusCounts['LOLOS_VERIFIKASI'] ?? 0)
            + (int) ($statusCounts['DIBUNDEL'] ?? 0)
            + (int) ($statusCounts['SELESAI_SP2D'] ?? 0);

        $queueCounts = [
            'menunggu_pptk' => $pendingPptkCount,
            'menunggu_verifikasi' => $pendingVerificationCount,
            'revisi_minor' => $revisiMinorCount,
            'revisi_mayor' => $revisiMayorCount,
            'lolos_verifikasi' => $verifiedCount,
        ];

        $summaryData = [
            'total_pagu' => $totalPagu,
            'total_terserap' => $totalRealisasi,
            'total_realisasi' => $totalRealisasi,
            'total_terkunci' => $totalTerkunci,
            'total_sisa' => $sisaPagu,
            'sisa_pagu' => $sisaPagu,
            'persentase_realisasi' => $persentaseRealisasi,
            'pending_pptk_count' => $pendingPptkCount,
            'pending_verification_count' => $pendingVerificationCount,
            'active_revisions_count' => $activeRevisionsCount,
            'verified_count' => $verifiedCount,
            'queue_counts' => $queueCounts,
        ];

        // 1. Alokasi 12 Bulan RAK
        $monthNames = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];

        $monthlySumsQuery = AnggaranKasBulanan::selectRaw('
            bulan,
            SUM(alokasi_pagu) as target,
            SUM(realisasi_bulan) as realisasi,
            SUM(terkunci_bulan) as terkunci
        ')->whereIn('anggaran_rekening_id', $rekeningIds)->groupBy('bulan');

        $monthlySums = $monthlySumsQuery->get()->keyBy('bulan');

        $currentMonth = (int) date('n');

        $monthlyAllocation = [];
        for ($m = 1; $m <= 12; $m++) {
            $row = $monthlySums->get($m);
            $target = (float) ($row?->target ?? 0);
            $realisasi = (float) ($row?->realisasi ?? 0);
            $terkunci = (float) ($row?->terkunci ?? 0);
            $sisa = round($target - $realisasi - $terkunci, 2);

            if ($m < $currentMonth) {
                $status = 'closed';
            } elseif ($m === $currentMonth) {
                $status = 'active';
            } else {
                $status = 'upcoming';
            }

            $monthlyAllocation[] = [
                'month' => $m,
                'name' => $monthNames[$m],
                'target' => $target,
                'realisasi' => $realisasi,
                'terkunci' => $terkunci,
                'sisa' => $sisa,
                'status' => $status,
            ];
        }

        // Subquery agregasi kas bulanan per rekening agar pagu_perubahan tidak terkalikan 12 bulan
        $kasPerRekeningSub = DB::table('anggaran_kas_bulanan')
            ->selectRaw('anggaran_rekening_id, SUM(realisasi_bulan) as terserap, SUM(terkunci_bulan) as terkunci')
            ->groupBy('anggaran_rekening_id');

        // 2. Agregasi Realisasi Unit Kerja (1 query agregasi SQL)
        $unitsQuery = UnitKerja::query()
            ->where('master_unit_kerja.is_active', true)
            ->leftJoin('anggaran_rekening', function ($join) use ($tahunAnggaran, $filterByAssignedSubkegiatan, $assignedSubkegiatanCodes) {
                $join->on('anggaran_rekening.unit_kerja_id', '=', 'master_unit_kerja.id')
                    ->where('anggaran_rekening.tahun_anggaran', '=', $tahunAnggaran);
                if ($filterByAssignedSubkegiatan) {
                    $join->whereIn('anggaran_rekening.kode_sub_kegiatan', $assignedSubkegiatanCodes);
                }
            })
            ->leftJoinSub($kasPerRekeningSub, 'kas_agg', function ($join) {
                $join->on('kas_agg.anggaran_rekening_id', '=', 'anggaran_rekening.id');
            })
            ->selectRaw('
                master_unit_kerja.id,
                master_unit_kerja.kode_unit,
                master_unit_kerja.nama_unit,
                COALESCE(SUM(anggaran_rekening.pagu_perubahan), 0) as pagu,
                COALESCE(SUM(kas_agg.terserap), 0) as terserap,
                COALESCE(SUM(kas_agg.terkunci), 0) as terkunci
            ')
            ->groupBy('master_unit_kerja.id', 'master_unit_kerja.kode_unit', 'master_unit_kerja.nama_unit')
            ->orderBy('master_unit_kerja.id');

        if ($isScopedToOwnUnit) {
            $unitsQuery->where('master_unit_kerja.id', $targetUnitId);
        }

        $units = $unitsQuery->get()->map(function ($row) {
            $pagu = (float) $row->pagu;
            $terserap = (float) $row->terserap;
            $terkunci = (float) $row->terkunci;

            return [
                'id' => $row->id,
                'code' => $row->kode_unit,
                'name' => $row->nama_unit,
                'pagu' => $pagu,
                'terserap' => $terserap,
                'terkunci' => $terkunci,
                'sisa' => max(0.0, $pagu - $terserap - $terkunci),
            ];
        })->values()->all();

        // 3. Breakdown Subkegiatan (1 query agregasi SQL)
        $subKegiatanQuery = DB::table('anggaran_rekening')
            ->where('anggaran_rekening.tahun_anggaran', $tahunAnggaran)
            ->leftJoinSub($kasPerRekeningSub, 'kas_agg', function ($join) {
                $join->on('kas_agg.anggaran_rekening_id', '=', 'anggaran_rekening.id');
            })
            ->selectRaw('
                anggaran_rekening.kode_sub_kegiatan as code,
                MIN(anggaran_rekening.nama_sub_kegiatan) as name,
                COALESCE(SUM(anggaran_rekening.pagu_perubahan), 0) as pagu,
                COALESCE(SUM(kas_agg.terserap), 0) as terserap,
                COALESCE(SUM(kas_agg.terkunci), 0) as terkunci,
                COUNT(anggaran_rekening.id) as rekening_count
            ')
            ->groupBy('anggaran_rekening.kode_sub_kegiatan')
            ->orderBy('anggaran_rekening.kode_sub_kegiatan');

        if ($isScopedToOwnUnit) {
            $subKegiatanQuery->where('anggaran_rekening.unit_kerja_id', $targetUnitId);
        }
        if ($filterByAssignedSubkegiatan) {
            $subKegiatanQuery->whereIn('anggaran_rekening.kode_sub_kegiatan', $assignedSubkegiatanCodes);
        }

        $subActivities = $subKegiatanQuery->get()->map(function ($row) {
            $pagu = (float) $row->pagu;
            $terserap = (float) $row->terserap;
            $terkunci = (float) $row->terkunci;

            return [
                'code' => (string) $row->code,
                'name' => $row->name,
                'pagu' => $pagu,
                'terserap' => $terserap,
                'terkunci' => $terkunci,
                'sisa' => max(0.0, $pagu - $terserap - $terkunci),
                'rekening_count' => (int) $row->rekening_count,
            ];
        })->values()->all();

        // 4. Aktivitas Terkini dari KuitansiRiwayat (scoped per tahun anggaran)
        $recentQuery = KuitansiRiwayat::with(['kuitansi.unitKerja', 'kuitansi.rekening', 'user'])
            ->latest('id');

        if ($hasEmptyPptkAssignments) {
            $recentQuery->whereRaw('1 = 0');
        } else {
            $recentQuery->whereHas('kuitansi', function ($q) use ($user, $tahunAnggaran, $isScopedToOwnUnit, $targetUnitId, $filterByAssignedSubkegiatan, $assignedSubkegiatanCodes) {
                $q->whereHas('rekening', function ($rq) use ($user, $tahunAnggaran, $filterByAssignedSubkegiatan, $assignedSubkegiatanCodes) {
                    $rq->where('tahun_anggaran', $tahunAnggaran);
                    if ($filterByAssignedSubkegiatan) {
                        $rq->visibleToPptk($user, $assignedSubkegiatanCodes);
                    }
                });
                if ($isScopedToOwnUnit) {
                    $q->where('unit_kerja_id', $targetUnitId);
                }
            });
        }

        $recentActivities = $recentQuery
            ->take(10)
            ->get()
            ->map(function (KuitansiRiwayat $riwayat) {
                $kuitansi = $riwayat->kuitansi;

                return [
                    'id' => $kuitansi?->nomor_kuitansi ?? "LOG-{$riwayat->id}",
                    'kuitansi_id' => $kuitansi?->id,
                    'action' => $riwayat->action,
                    'unit' => $kuitansi?->unitKerja?->nama_unit ?? 'Unit Kerja',
                    'kegiatan' => $kuitansi?->rekening?->nama_sub_kegiatan ?? $riwayat->action,
                    'uraian' => $riwayat->catatan ?: ($kuitansi?->uraian ?? 'Aktivitas Verifikasi'),
                    'kategori' => $kuitansi?->rekening?->kategori_belanja ?? 'B.1',
                    'nominal' => (float) ($kuitansi?->nominal_bruto ?? 0),
                    'tanggal' => $riwayat->created_at?->format('Y-m-d') ?? date('Y-m-d'),
                    'timestamp' => $riwayat->created_at?->format('d/m/Y H:i'),
                    'status' => $riwayat->status_baru ?: ($kuitansi?->status ?? 'DRAFT'),
                    'actor_name' => $riwayat->user?->name ?? 'Sistem / Arsip Pegawai',
                    'actor_role' => $riwayat->user?->role ?? null,
                    'verifikator' => $riwayat->user?->name ?? 'Sistem / Verifikator',
                ];
            })->values()->all();

        // 5. Meta Dataset
        $unitCount = $isScopedToOwnUnit ? ($targetUnitId !== null ? 1 : 0) : UnitKerja::where('is_active', true)->count();
        $subActivityCount = count($subActivities);
        $rekeningCount = $rekeningIds->count();

        $meta = [
            'fiscal_year' => $tahunAnggaran,
            'district' => 'Kecamatan Tarogong Kidul',
            'district_code' => '32.05.01',
            'dataset_name' => 'RAK Perubahan '.$tahunAnggaran,
            'total_budget' => $totalPagu,
            'total_units' => $unitCount,
            'unit_count' => $unitCount,
            'total_sub_activities' => $subActivityCount,
            'sub_activity_count' => $subActivityCount,
            'total_accounts' => $rekeningCount,
            'rekening_count' => $rekeningCount,
        ];

        $payload = array_merge($summaryData, [
            'summary' => $summaryData,
            'meta' => $meta,
            'units' => $units,
            'sub_activities' => $subActivities,
            'monthly_allocation' => $monthlyAllocation,
            'recent_activities' => $recentActivities,
        ]);

        return $this->successResponse($payload, 'Ringkasan RAK berhasil dimuat');
    }

    /**
     * Endpoint daftar unit kerja (budgetService.getUnits)
     */
    public function units(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = UnitKerja::where('is_active', true);

        if ($user && ! $user->isSkpdWide()) {
            $query->where('id', $user->unit_kerja_id);
        }

        $units = $query->get()->map(function ($u) {
            return [
                'id' => $u->id,
                'code' => $u->kode_unit,
                'name' => $u->nama_unit,
                'nama_unit' => $u->nama_unit,
                'type' => $u->tipe,
            ];
        });

        return $this->successResponse($units, 'Daftar unit kerja berhasil dimuat');
    }

    /**
     * Endpoint daftar subkegiatan dan rekening belanja berdasarkan unit_id (budgetService.getSubActivitiesByUnit)
     */
    public function subActivities(Request $request): JsonResponse
    {
        $user = $request->user();
        $tahunAnggaran = $request->filled('tahun_anggaran')
            ? (int) $request->input('tahun_anggaran')
            : null;
        $query = AnggaranRekening::query();
        if ($tahunAnggaran !== null) {
            $query->where('tahun_anggaran', $tahunAnggaran);
        }

        $targetUnitId = null;
        if ($user && (! $user->isSkpdWide() || ($request->boolean('for_input') && ! $user->canInputCrossUnit()))) {
            if ($user->unit_kerja_id) {
                $targetUnitId = (int) $user->unit_kerja_id;
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif ($request->filled('unit_id')) {
            $targetUnitId = (int) $request->input('unit_id');
        }

        $isPptk = $user && ($user->isPptkRole() || $user->hasAnyRole(['PPTK_KEC', 'PPTK_KEL']));
        $assignedCodes = $isPptk ? $user->assignedSubkegiatanCodes() : [];

        if ($isPptk && $assignedCodes === []) {
            $query->whereRaw('1 = 0');
        } elseif ($targetUnitId !== null) {
            $includeKecamatanSppd = $request->boolean('include_kecamatan_sppd');
            $targetUnit = $includeKecamatanSppd ? UnitKerja::find($targetUnitId) : null;

            if ($includeKecamatanSppd && $targetUnit?->tipe === 'KELURAHAN') {
                $kecamatanIds = UnitKerja::where('tipe', 'KECAMATAN')->pluck('id');
                $query->where(function ($q) use ($targetUnitId, $kecamatanIds, $assignedCodes) {
                    $q->where(function ($uq) use ($targetUnitId, $assignedCodes) {
                        $uq->where('unit_kerja_id', $targetUnitId);
                        if ($assignedCodes !== []) {
                            $uq->whereIn('kode_sub_kegiatan', $assignedCodes);
                        }
                    });
                    if ($kecamatanIds->isNotEmpty()) {
                        $q->orWhere(function ($kq) use ($kecamatanIds) {
                            $kq->whereIn('unit_kerja_id', $kecamatanIds)->sppd();
                        });
                    }
                });
            } else {
                $query->where('unit_kerja_id', $targetUnitId);
                if ($assignedCodes !== []) {
                    $query->whereIn('kode_sub_kegiatan', $assignedCodes);
                }
            }
        } elseif ($assignedCodes !== []) {
            $query->whereIn('kode_sub_kegiatan', $assignedCodes);
        }

        $records = $query->orderBy('kode_sub_kegiatan')
            ->orderBy('kode_rekening')
            ->get();

        // Group by unit_kerja_id + subkegiatan agar sesuai struktur RAKSelectorModal tanpa kolisi lintas unit
        $grouped = $records->groupBy(fn ($item) => $item->unit_kerja_id.'|'.$item->kode_sub_kegiatan)->map(function ($items) {
            $first = $items->first();

            return [
                'id' => $first->unit_kerja_id.'|'.$first->kode_sub_kegiatan, // ID komposit unit + subkegiatan agar tidak kolisi lintas unit
                'unit_id' => $first->unit_kerja_id,
                'code' => $first->kode_sub_kegiatan,
                'name' => $first->nama_sub_kegiatan,
                'category' => $first->kategori_belanja ?? 'B.1',
                'rekening' => $items->map(function ($r) {
                    return [
                        'id' => $r->id,
                        'tahun_anggaran' => (int) $r->tahun_anggaran,
                        'code' => $r->kode_rekening,
                        'name' => $r->nama_rekening,
                        'kategori' => $r->kategori_belanja ?? 'B.1',
                        'pagu_murni' => (float) $r->pagu_murni,
                        'pagu_perubahan' => (float) $r->pagu_perubahan,
                    ];
                })->values()->all(),
            ];
        })->values()->all();

        return $this->successResponse($grouped, 'Daftar sub kegiatan dan rekening berhasil dimuat');
    }

    /**
     * Endpoint alokasi RAK bulanan dan akumulasi carry-over (budgetService.getRakContext)
     */
    public function rakContext(Request $request, int|string $rekeningId): JsonResponse
    {
        $user = $request->user();
        if (! ctype_digit((string) $rekeningId)) {
            return $this->errorResponse('REKENING_NOT_FOUND', 'Rekening anggaran tidak ditemukan.', null, 404);
        }

        $rekening = AnggaranRekening::find($rekeningId);
        if (! $rekening) {
            return $this->errorResponse('REKENING_NOT_FOUND', 'Rekening anggaran tidak ditemukan.', null, 404);
        }

        if ($user && ! $user->canAccessRekening($rekening)) {
            return $this->errorResponse('FORBIDDEN', 'Anda tidak memiliki hak akses untuk melihat RAK rekening ini.', null, 403);
        }

        $month = $request->filled('month') ? (int) $request->input('month') : (int) date('n');

        try {
            $data = $this->budgetService->getPopupAllocationData((string) $rekeningId, $month);

            return $this->successResponse($data, 'Data kuota RAK bulanan berhasil dimuat');
        } catch (PaguOverlimitException $e) {
            return $this->errorResponse('PAGU_OVERLIMIT', $e->getMessage(), null, 422);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse('INVALID_RAK_REQUEST', $e->getMessage(), null, 422);
        }
    }
}
