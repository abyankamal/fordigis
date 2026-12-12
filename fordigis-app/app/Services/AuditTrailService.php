<?php

namespace App\Services;

use App\Models\Kuitansi;
use App\Models\KuitansiRiwayat;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request;

class AuditTrailService
{
    /**
     * Merekam mutasi status atau aksi finansial kuitansi ke dalam tabel audit kuitansi_riwayat.
     *
     * @param  array<string, mixed>|null  $metadata
     */
    public function log(
        Kuitansi $kuitansi,
        string $action,
        ?string $statusLama = null,
        ?string $statusBaru = null,
        ?string $catatan = null,
        ?User $user = null,
        ?array $metadata = null,
        ?string $ipAddress = null
    ): KuitansiRiwayat {
        $actor = $user ?? Auth::user();
        $ip = $ipAddress ?? (app()->runningInConsole() ? null : Request::ip());

        return KuitansiRiwayat::create([
            'kuitansi_id' => $kuitansi->id,
            'user_id' => $actor?->id,
            'action' => $action,
            'status_lama' => $statusLama,
            'status_baru' => $statusBaru,
            'catatan' => $catatan,
            'metadata' => $metadata,
            'ip_address' => $ip,
        ]);
    }

    /**
     * Merekam event otomatis sistem (CLI/Scheduler) tanpa fallback ke Auth::user().
     *
     * @param  array<string, mixed>|null  $metadata
     */
    public function logSystem(
        Kuitansi $kuitansi,
        string $action,
        ?string $statusLama = null,
        ?string $statusBaru = null,
        ?string $catatan = null,
        ?array $metadata = null
    ): KuitansiRiwayat {
        return KuitansiRiwayat::create([
            'kuitansi_id' => $kuitansi->id,
            'user_id' => null,
            'action' => $action,
            'status_lama' => $statusLama,
            'status_baru' => $statusBaru,
            'catatan' => $catatan,
            'metadata' => $metadata,
            'ip_address' => null,
        ]);
    }
}
