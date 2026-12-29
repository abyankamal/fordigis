<?php

namespace App\Services;

use App\Contracts\BudgetReservationServiceInterface;
use App\Exceptions\PaguOverlimitException;
use App\Models\AnggaranKasBulanan;
use App\Models\AnggaranRekening;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class BudgetReservationService implements BudgetReservationServiceInterface
{
    /**
     * Mengambil sisa pagu tahunan rekening untuk konteks pemilihan bulan RAK (1..12) tanpa batas pagu per bulan.
     *
     * @return array<string, mixed>
     *
     * @throws PaguOverlimitException
     */
    public function getPopupAllocationData(string $anggaranRekeningId, int $bulanDipilih, ?int $activeMonth = null): array
    {
        if ($bulanDipilih < 1 || $bulanDipilih > 12) {
            throw new InvalidArgumentException("Bulan RAK tidak valid: {$bulanDipilih}.");
        }

        $rekening = AnggaranRekening::find($anggaranRekeningId);
        $rows = AnggaranKasBulanan::where('anggaran_rekening_id', $anggaranRekeningId)
            ->orderBy('bulan', 'asc')
            ->get();

        if (! $rekening || $rows->isEmpty()) {
            throw new PaguOverlimitException(
                "Alokasi RAK bulan {$bulanDipilih} untuk rekening {$anggaranRekeningId} belum diimpor."
            );
        }

        $systemMonth = $activeMonth ?? (int) date('n');
        $isFutureMonth = $bulanDipilih > $systemMonth;
        $context = $this->calculateAnnualBudgetContext($rekening, $rows);
        $statusLock = 'OPEN';
        $sisaDapatDigunakan = $context['sisa_dapat_digunakan'];

        return [
            'rekening_id' => $anggaranRekeningId,
            'tahun_anggaran' => (int) $rekening->tahun_anggaran,
            'selected_month' => $bulanDipilih,
            'active_system_month' => $systemMonth,
            'is_future_month' => $isFutureMonth,
            'pagu_murni_bulan' => $context['pagu_murni_bulan'],
            'carry_over_lalu' => $context['carry_over_lalu'],
            'total_tersedia' => $context['total_tersedia'],
            'terkunci_komitmen' => $context['terkunci_komitmen'],
            'sisa_dapat_digunakan' => $sisaDapatDigunakan,
            'status_lock' => $statusLock,
        ];
    }

    /**
     * Mengunci pagu kuitansi saat disubmit ke PPTK menggunakan transaksi atomik dan pessimistic row locking.
     *
     * @throws PaguOverlimitException
     * @throws InvalidArgumentException
     */
    public function reserveBudget(string $anggaranRekeningId, int $bulan, float $nominalBruto, ?int $activeMonth = null): void
    {
        if ($bulan < 1 || $bulan > 12) {
            throw new InvalidArgumentException("Bulan anggaran tidak valid: {$bulan}. Harus antara 1 dan 12.");
        }

        if ($nominalBruto <= 0.0) {
            throw new InvalidArgumentException("Nominal reservasi anggaran harus lebih besar dari 0. Diberikan: {$nominalBruto}");
        }

        DB::transaction(function () use ($anggaranRekeningId, $bulan, $nominalBruto) {
            // Kunci rekening lalu seluruh baris kas bulanan secara deterministik (ORDER BY bulan ASC)
            $rekening = AnggaranRekening::whereKey($anggaranRekeningId)->lockForUpdate()->first();
            $rows = AnggaranKasBulanan::where('anggaran_rekening_id', $anggaranRekeningId)
                ->orderBy('bulan', 'asc')
                ->lockForUpdate()
                ->get()
                ->keyBy('bulan');

            $targetRow = $rows->get($bulan);
            if (! $rekening || $rows->isEmpty() || ! $targetRow) {
                throw new PaguOverlimitException("Alokasi RAK bulan {$bulan} untuk rekening {$anggaranRekeningId} belum diimpor.");
            }

            $context = $this->calculateAnnualBudgetContext($rekening, $rows);
            $nominalCents = (int) round($nominalBruto * 100);

            if ($nominalCents > $context['sisa_dapat_digunakan_cents']) {
                throw new PaguOverlimitException(
                    sprintf(
                        'Alokasi pagu tidak mencukupi. Dibutuhkan: Rp %s, Tersedia: Rp %s.',
                        number_format($nominalBruto, 2, ',', '.'),
                        number_format($context['sisa_dapat_digunakan'], 2, ',', '.')
                    )
                );
            }

            $terkunciCents = (int) round((float) $targetRow->terkunci_bulan * 100);
            $targetRow->terkunci_bulan = ($terkunciCents + $nominalCents) / 100;
            $targetRow->save();
        });
    }

    /**
     * Melepas kuncian pagu jika kuitansi ditolak revisi mayor atau dibatalkan oleh operator.
     */
    public function releaseBudget(string $anggaranRekeningId, int $bulan, float $nominalBruto): void
    {
        if ($bulan < 1 || $bulan > 12) {
            throw new InvalidArgumentException("Bulan anggaran tidak valid: {$bulan}. Harus antara 1 dan 12.");
        }

        if ($nominalBruto <= 0.0) {
            throw new InvalidArgumentException("Nominal pelepasan anggaran harus lebih besar dari 0. Diberikan: {$nominalBruto}");
        }

        DB::transaction(function () use ($anggaranRekeningId, $bulan, $nominalBruto) {
            $targetRow = AnggaranKasBulanan::where('anggaran_rekening_id', $anggaranRekeningId)
                ->where('bulan', $bulan)
                ->lockForUpdate()
                ->first();

            if ($targetRow) {
                $terkunciCents = (int) round((float) $targetRow->terkunci_bulan * 100);
                $nominalCents = (int) round($nominalBruto * 100);
                $targetRow->terkunci_bulan = max(0, $terkunciCents - $nominalCents) / 100;
                $targetRow->save();
            }
        });
    }

    /**
     * Membukukan pagu yang terkunci menjadi realisasi belanja definitif (saat SP2D SIPD-RI dicatat).
     */
    public function settleBudget(string $anggaranRekeningId, int $bulan, float $nominalRealisasi): void
    {
        if ($bulan < 1 || $bulan > 12) {
            throw new InvalidArgumentException("Bulan anggaran tidak valid: {$bulan}. Harus antara 1 dan 12.");
        }

        if ($nominalRealisasi <= 0.0) {
            throw new InvalidArgumentException('Nominal realisasi belanja harus lebih besar dari nol.');
        }

        DB::transaction(function () use ($anggaranRekeningId, $bulan, $nominalRealisasi) {
            $targetRow = AnggaranKasBulanan::where('anggaran_rekening_id', $anggaranRekeningId)
                ->where('bulan', $bulan)
                ->lockForUpdate()
                ->first();

            if (! $targetRow) {
                throw new PaguOverlimitException("Alokasi RAK bulan {$bulan} untuk rekening {$anggaranRekeningId} belum tersedia.");
            }

            $nominalCents = (int) round($nominalRealisasi * 100);
            $terkunciCents = (int) round((float) $targetRow->terkunci_bulan * 100);
            $realisasiCents = (int) round((float) $targetRow->realisasi_bulan * 100);

            if ($terkunciCents < $nominalCents) {
                throw new PaguOverlimitException(
                    sprintf(
                        'Pagu terkunci tidak mencukupi untuk dibukukan menjadi realisasi. Terkunci: Rp %s, Realisasi: Rp %s.',
                        number_format($terkunciCents / 100, 2, ',', '.'),
                        number_format($nominalCents / 100, 2, ',', '.')
                    )
                );
            }

            $targetRow->terkunci_bulan = ($terkunciCents - $nominalCents) / 100;
            $targetRow->realisasi_bulan = ($realisasiCents + $nominalCents) / 100;
            $targetRow->save();
        });
    }

    /**
     * Menghitung konteks sisa pagu tahunan rekening (dalam sen integer) tanpa pembatasan pagu per bulan.
     *
     * @param  Collection<int|string, AnggaranKasBulanan>  $rows
     * @return array{
     *     pagu_murni_bulan: float,
     *     carry_over_lalu: float,
     *     total_tersedia: float,
     *     terkunci_komitmen: float,
     *     sisa_dapat_digunakan: float,
     *     sisa_dapat_digunakan_cents: int
     * }
     */
    private function calculateAnnualBudgetContext(AnggaranRekening $rekening, Collection $rows): array
    {
        $paguTahunanCents = (int) round((float) $rekening->pagu_perubahan * 100);
        if ($paguTahunanCents <= 0) {
            $paguTahunanCents = $rows->sum(fn (AnggaranKasBulanan $r): int => (int) round((float) $r->alokasi_pagu * 100));
        }

        $realisasiCents = $rows->sum(fn (AnggaranKasBulanan $r): int => (int) round((float) $r->realisasi_bulan * 100));
        $terkunciCents = $rows->sum(fn (AnggaranKasBulanan $r): int => (int) round((float) $r->terkunci_bulan * 100));

        $totalTersediaCents = max(0, $paguTahunanCents - $realisasiCents);
        $sisaDapatDigunakanCents = max(0, $totalTersediaCents - $terkunciCents);

        return [
            'pagu_murni_bulan' => round($totalTersediaCents / 100, 2),
            'carry_over_lalu' => 0.0,
            'total_tersedia' => round($totalTersediaCents / 100, 2),
            'terkunci_komitmen' => round($terkunciCents / 100, 2),
            'sisa_dapat_digunakan' => round($sisaDapatDigunakanCents / 100, 2),
            'sisa_dapat_digunakan_cents' => $sisaDapatDigunakanCents,
        ];
    }
}
