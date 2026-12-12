<?php

namespace App\Console\Commands;

use App\Models\Kuitansi;
use App\Services\AuditTrailService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CheckSlaBreachCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'sitaliti:check-sla';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Memindai kuitansi berstatus REVISI_MINOR yang melewati tenggat SLA dan mencatat peringatan ke audit trail';

    /**
     * Execute the console command.
     */
    public function handle(AuditTrailService $auditTrail): int
    {
        $this->info('Memulai pemindaian kepatuhan SLA kuitansi...');

        $breachedList = Kuitansi::with('unitKerja')
            ->where('status', 'REVISI_MINOR')
            ->whereNotNull('tenggat_sla')
            ->where('tenggat_sla', '<', now())
            ->get();

        if ($breachedList->isEmpty()) {
            $this->info('Tidak ditemukan kuitansi yang melanggar SLA. Seluruh antrean revisi terpantau tertib.');

            return self::SUCCESS;
        }

        $tableRows = [];
        $loggedCount = 0;

        foreach ($breachedList as $candidate) {
            DB::transaction(function () use ($candidate, $auditTrail, &$tableRows, &$loggedCount): void {
                $kuitansi = Kuitansi::with('unitKerja')
                    ->whereKey($candidate->id)
                    ->lockForUpdate()
                    ->first();

                if (! $kuitansi || $kuitansi->status !== 'REVISI_MINOR' || $kuitansi->tenggat_sla === null || ! $kuitansi->tenggat_sla->lt(now())) {
                    return;
                }

                $deadlineIso = $kuitansi->tenggat_sla?->toIso8601String();
                $alreadyLogged = $kuitansi->riwayat()
                    ->where('action', 'SLA_BREACHED')
                    ->get(['id', 'metadata'])
                    ->contains(fn ($r): bool => ($r->metadata['tenggat_sla'] ?? null) === $deadlineIso);

                if (! $alreadyLogged) {
                    $auditTrail->logSystem(
                        kuitansi: $kuitansi,
                        action: 'SLA_BREACHED',
                        statusLama: $kuitansi->status,
                        statusBaru: $kuitansi->status,
                        catatan: 'Peringatan SLA: Kuitansi telah melampaui tenggat batas revisi 2 hari kerja.',
                        metadata: [
                            'tenggat_sla' => $deadlineIso,
                            'overdue_hours' => abs((float) $kuitansi->sla_remaining_hours),
                            'detected_by' => 'artisan:sitaliti:check-sla',
                        ]
                    );
                    $loggedCount++;
                }

                $tableRows[] = [
                    $kuitansi->id,
                    $kuitansi->nomor_kuitansi,
                    $kuitansi->unitKerja?->nama_unit ?? '-',
                    $kuitansi->tenggat_sla?->locale('id')->translatedFormat('d M Y H:i') ?? '-',
                    abs((float) $kuitansi->sla_remaining_hours).' jam',
                    $alreadyLogged ? 'Tercatat Sebelumnya' : 'Baru Dicatat',
                ];
            });
        }

        $this->table(
            ['ID', 'Nomor Kuitansi', 'Unit Kerja', 'Tenggat SLA', 'Terlambat', 'Status Audit'],
            $tableRows
        );

        $detectedCount = count($tableRows);
        $this->warn("Ditemukan {$detectedCount} kuitansi melanggar SLA ({$loggedCount} peringatan baru dicatat ke riwayat audit).");

        return self::SUCCESS;
    }
}
