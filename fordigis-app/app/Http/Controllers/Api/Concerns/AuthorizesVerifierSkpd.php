<?php

namespace App\Http\Controllers\Api\Concerns;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

trait AuthorizesVerifierSkpd
{
    private function ensureVerifierSkpd(Request $request, string $message = 'Hanya PPK Kecamatan (Verifikator / Sekmat) yang berwenang mengakses fitur ini.'): ?JsonResponse
    {
        $user = $request->user();
        if (! $user || (! $user->isVerifierSkpdRole() && ! $user->hasAnyRole(['VERIFIKATOR', 'SEKMAT']))) {
            return $this->errorResponse('FORBIDDEN', $message, null, 403);
        }

        return null;
    }
}
