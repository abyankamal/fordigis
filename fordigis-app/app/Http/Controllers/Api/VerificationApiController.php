<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ForbiddenActionException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponseTrait;
use App\Models\Kuitansi;
use App\Services\VerificationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

class VerificationApiController extends Controller
{
    use ApiResponseTrait;

    public function __construct(
        protected VerificationService $verificationService
    ) {}

    /**
     * Endpoint antrean kuitansi untuk verifikator (GET /api/v1/verification/queue).
     */
    public function getQueue(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return $this->errorResponse('UNAUTHENTICATED', 'Sesi pengguna tidak valid.', null, 401);
        }

        $userId = (string) $user->id;
        $role = (string) $user->role;
        $filters = $request->only(['status', 'unit_id', 'limit']);

        $queue = $this->verificationService->getQueue($userId, $role, $filters);

        return $this->successResponse($queue, 'Daftar antrean verifikasi kuitansi berhasil dimuat');
    }

    /**
     * Endpoint detail kuitansi & dynamic checklist untuk split-screen workspace (GET /api/v1/verification/{id}).
     */
    public function getDetail(Request $request, string|int $id): JsonResponse
    {
        $kuitansi = Kuitansi::resolveByIdOrNumber($id, ['unitKerja']);

        if (! $kuitansi) {
            return $this->errorResponse(
                'RECEIPT_NOT_FOUND',
                'Kuitansi tidak ditemukan.',
                null,
                404
            );
        }

        $user = $request->user();
        if ($user && ! $user->canAccessReceipt($kuitansi)) {
            return $this->errorResponse(
                'FORBIDDEN',
                'Anda tidak memiliki hak akses untuk detail verifikasi kuitansi ini.',
                null,
                403
            );
        }

        if ($user && $user->role === 'BP' && ! $user->isVerifierSkpdRole() && $kuitansi->unitKerja?->tipe !== 'KELURAHAN') {
            return $this->errorResponse(
                'FORBIDDEN',
                'BP Kecamatan hanya berwenang memverifikasi kuitansi milik unit Kelurahan.',
                null,
                403
            );
        }

        try {
            $detail = $this->verificationService->getDetailForWorkspace((string) $kuitansi->id);

            return $this->successResponse($detail, 'Detail verifikasi kuitansi berhasil dimuat');
        } catch (ModelNotFoundException $e) {
            return $this->errorResponse(
                'RECEIPT_NOT_FOUND',
                'Kuitansi tidak ditemukan.',
                null,
                404
            );
        } catch (Throwable $e) {
            return $this->serverErrorResponse('LOAD_DETAIL_FAILED', $e);
        }
    }

    /**
     * Endpoint eksekusi aksi verifikasi (POST /api/v1/verification/{id}/action).
     * Mendukung VERIFIED (Lolos), REVISION_MINOR (Revisi Minor + SLA 2 hari), REVISION_MAJOR (Revisi Mayor + Release Budget).
     */
    public function processAction(Request $request, string|int $id): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'string', 'in:VERIFIED,LOLOS_VERIFIKASI,REVISION_MINOR,REVISI_MINOR,REVISION_MAJOR,REVISI_MAYOR,DITOLAK'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'checklist_results' => ['nullable', 'array'],
            'checklist_results.*.item_id' => ['required', 'integer'],
            'checklist_results.*.status' => ['required', 'string', 'in:SESUAI,TIDAK_SESUAI,BELUM_DIPERIKSA'],
            'checklist_results.*.notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $user = $request->user();
        if (! $user) {
            return $this->errorResponse('UNAUTHENTICATED', 'Sesi pengguna tidak valid.', null, 401);
        }

        if (! $user->canVerifyReceipt() || ! $user->can('verification.process_action')) {
            return $this->errorResponse(
                'FORBIDDEN',
                'Hanya BP Kecamatan atau Kasubag Keuangan (Verifikator) yang berwenang memproses keputusan verifikasi.',
                null,
                403
            );
        }

        $verifierUserId = (string) $user->id;

        try {
            $result = $this->verificationService->processAction(
                (string) $id,
                $validated['action'],
                $validated,
                $verifierUserId
            );

            return $this->successResponse($result, $result['message']);
        } catch (ModelNotFoundException $e) {
            return $this->errorResponse(
                'RECEIPT_NOT_FOUND',
                'Kuitansi tidak ditemukan.',
                null,
                404
            );
        } catch (ValidationException $e) {
            return $this->errorResponse(
                'SPPD_SCHEDULE_CONFLICT',
                $e->getMessage(),
                $e->errors(),
                422
            );
        } catch (ForbiddenActionException $e) {
            return $this->errorResponse(
                'FORBIDDEN',
                $e->getMessage(),
                null,
                403
            );
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse(
                'INVALID_ACTION',
                $e->getMessage(),
                null,
                422
            );
        } catch (Throwable $e) {
            return $this->serverErrorResponse('VERIFICATION_ACTION_FAILED', $e);
        }
    }

    /**
     * Endpoint pembatalan hasil verifikasi (POST /api/v1/verification/{id}/revoke).
     * Khusus VERIFIKATOR atau SEKMAT untuk kuitansi LOLOS_VERIFIKASI yang belum dibundel.
     */
    public function revoke(Request $request, string|int $id): JsonResponse
    {
        $user = $request->user();
        if (! $user) {
            return $this->errorResponse('UNAUTHENTICATED', 'Sesi pengguna tidak valid.', null, 401);
        }

        if (! $user->isVerifierSkpdRole()) {
            return $this->errorResponse(
                'FORBIDDEN',
                'Hanya Verifikator atau Sekmat yang berwenang membatalkan hasil verifikasi.',
                null,
                403
            );
        }

        $validated = $request->validate([
            'alasan' => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        try {
            $result = $this->verificationService->revokeVerification($id, $validated['alasan'], $user);

            return $this->successResponse($result, $result['message']);
        } catch (ModelNotFoundException $e) {
            return $this->errorResponse('RECEIPT_NOT_FOUND', 'Kuitansi tidak ditemukan.', null, 404);
        } catch (ForbiddenActionException $e) {
            return $this->errorResponse('FORBIDDEN', $e->getMessage(), null, 403);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse('INVALID_ACTION', $e->getMessage(), null, 422);
        } catch (Throwable $e) {
            return $this->serverErrorResponse('VERIFICATION_REVOKE_FAILED', $e);
        }
    }
}
