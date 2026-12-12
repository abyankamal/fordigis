<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ForbiddenActionException;
use App\Exceptions\PaguOverlimitException;
use App\Http\Controllers\Api\Concerns\AuthorizesOperatorReceipt;
use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponseTrait;
use App\Models\Kuitansi;
use App\Services\ReceiptWorkflowService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

class ReceiptWorkflowApiController extends Controller
{
    use ApiResponseTrait;
    use AuthorizesOperatorReceipt;

    public function __construct(
        protected ReceiptWorkflowService $workflowService
    ) {}

    /**
     * Endpoint kirim ulang kuitansi REVISI_MINOR ke Verifikator (POST /api/v1/receipts/{id}/resubmit-revision).
     */
    public function resubmitRevision(Request $request, int|string $id): JsonResponse
    {
        $resolved = $this->findAuthorizedOperatorReceipt($request, $id);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }
        $kuitansi = $resolved;

        try {
            $updated = $this->workflowService->resubmitMinorRevision($kuitansi->id, $request->user());

            return $this->successResponse([
                'id' => $updated->id,
                'nomor_kuitansi' => $updated->nomor_kuitansi,
                'status' => $updated->status,
            ], 'Kuitansi revisi minor berhasil dikirim ulang ke Verifikator');
        } catch (ValidationException $e) {
            return $this->errorResponse('SPPD_SCHEDULE_CONFLICT', $e->getMessage(), $e->errors(), 422);
        } catch (ForbiddenActionException $e) {
            return $this->errorResponse('FORBIDDEN', $e->getMessage(), null, 403);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse('INVALID_RECEIPT_STATE', $e->getMessage(), null, 422);
        } catch (Throwable $e) {
            return $this->serverErrorResponse('RESUBMIT_REVISION_FAILED', $e);
        }
    }

    /**
     * Endpoint penarikan kuitansi kembali ke DRAFT oleh Operator pembuatnya (POST /api/v1/receipts/{id}/recall).
     */
    public function recall(Request $request, int|string $id): JsonResponse
    {
        $validated = $request->validate([
            'alasan' => ['nullable', 'string', 'max:1000'],
        ]);

        $resolved = $this->findAuthorizedOperatorReceipt($request, $id);
        if ($resolved instanceof JsonResponse) {
            return $resolved;
        }
        $kuitansi = $resolved;

        try {
            $updated = $this->workflowService->recallByOperator(
                $kuitansi->id,
                $validated['alasan'] ?? null,
                $request->user()
            );

            return $this->successResponse([
                'id' => $updated->id,
                'nomor_kuitansi' => $updated->nomor_kuitansi,
                'status' => $updated->status,
            ], 'Kuitansi berhasil ditarik kembali ke DRAFT dan pagu anggaran telah dipulihkan');
        } catch (ForbiddenActionException $e) {
            return $this->errorResponse('FORBIDDEN', $e->getMessage(), null, 403);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse('INVALID_RECEIPT_STATE', $e->getMessage(), null, 422);
        } catch (Throwable $e) {
            return $this->serverErrorResponse('RECALL_RECEIPT_FAILED', $e);
        }
    }

    /**
     * Endpoint pengajuan kuitansi ke PPTK yang mengunci pagu anggaran (POST /api/v1/receipts/{id}/submit).
     */
    public function submit(Request $request, int|string $id): JsonResponse
    {
        $kuitansi = Kuitansi::resolveByIdOrNumber($id);

        if (! $kuitansi) {
            return $this->errorResponse('RECEIPT_NOT_FOUND', 'Kuitansi tidak ditemukan.', null, 404);
        }

        $user = $request->user();
        if ($user && ! $user->canMutateReceipt($kuitansi)) {
            return $this->errorResponse('FORBIDDEN', 'Anda tidak memiliki hak akses untuk mengajukan kuitansi ini.', null, 403);
        }

        try {
            $updated = $this->workflowService->submitToPptk($kuitansi->id, $user);

            $message = match ($updated->status) {
                'LOLOS_VERIFIKASI' => 'Kuitansi berhasil diajukan, pagu anggaran dikunci, dan langsung berstatus LOLOS_VERIFIKASI',
                'MENUNGGU_PPTK' => 'Kuitansi berhasil diajukan ke PPTK dan pagu anggaran telah dikunci',
                default => 'Kuitansi berhasil diajukan ke antrean verifikasi dan pagu anggaran telah dikunci',
            };

            return $this->successResponse([
                'id' => $updated->id,
                'nomor_kuitansi' => $updated->nomor_kuitansi,
                'status' => $updated->status,
                'tanggal_submit' => $updated->tanggal_submit,
                'qr_token' => $updated->qr_token,
            ], $message);
        } catch (PaguOverlimitException $e) {
            return $this->errorResponse('PAGU_OVERLIMIT', $e->getMessage(), null, 422);
        } catch (ValidationException $e) {
            return $this->errorResponse('SPPD_SCHEDULE_CONFLICT', $e->getMessage(), $e->errors(), 422);
        } catch (ForbiddenActionException $e) {
            return $this->errorResponse('FORBIDDEN', $e->getMessage(), null, 403);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse('INVALID_RECEIPT_STATE', $e->getMessage(), null, 422);
        } catch (Throwable $e) {
            return $this->serverErrorResponse('SUBMIT_RECEIPT_FAILED', $e);
        }
    }

    /**
     * Endpoint persetujuan kuitansi oleh PPTK (POST /api/v1/receipts/{id}/pptk-approve).
     */
    public function pptkApprove(Request $request, int|string $id): JsonResponse
    {
        $validated = $request->validate([
            'catatan' => ['nullable', 'string', 'max:1000'],
        ]);

        $kuitansi = Kuitansi::resolveByIdOrNumber($id);
        if (! $kuitansi) {
            return $this->errorResponse('RECEIPT_NOT_FOUND', 'Kuitansi tidak ditemukan.', null, 404);
        }

        $user = $request->user();
        if ($user && ! $user->canAccessReceipt($kuitansi)) {
            return $this->errorResponse('FORBIDDEN', 'Anda tidak memiliki hak akses untuk memproses kuitansi ini.', null, 403);
        }

        try {
            $updated = $this->workflowService->approveByPptk(
                $kuitansi->id,
                $validated['catatan'] ?? null,
                $user
            );

            return $this->successResponse([
                'id' => $updated->id,
                'nomor_kuitansi' => $updated->nomor_kuitansi,
                'status' => $updated->status,
                'pptk_user_id' => $updated->pptk_user_id,
                'tanggal_pptk_approve' => $updated->tanggal_pptk_approve,
                'catatan_pptk' => $updated->catatan_pptk,
            ], 'Kuitansi berhasil disetujui oleh PPTK dan diteruskan ke Tim Verifikator');
        } catch (ModelNotFoundException $e) {
            return $this->errorResponse('RECEIPT_NOT_FOUND', 'Kuitansi tidak ditemukan.', null, 404);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse('INVALID_STATE', $e->getMessage(), null, 422);
        } catch (Throwable $e) {
            return $this->serverErrorResponse('PPTK_APPROVE_FAILED', $e);
        }
    }

    /**
     * Endpoint penolakan kuitansi oleh PPTK (POST /api/v1/receipts/{id}/pptk-reject).
     */
    public function pptkReject(Request $request, int|string $id): JsonResponse
    {
        $validated = $request->validate([
            'alasan' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $kuitansi = Kuitansi::resolveByIdOrNumber($id);
        if (! $kuitansi) {
            return $this->errorResponse('RECEIPT_NOT_FOUND', 'Kuitansi tidak ditemukan.', null, 404);
        }

        $user = $request->user();
        if ($user && ! $user->canAccessReceipt($kuitansi)) {
            return $this->errorResponse('FORBIDDEN', 'Anda tidak memiliki hak akses untuk memproses kuitansi ini.', null, 403);
        }

        try {
            $updated = $this->workflowService->rejectByPptk(
                $kuitansi->id,
                $validated['alasan'],
                $user
            );

            return $this->successResponse([
                'id' => $updated->id,
                'nomor_kuitansi' => $updated->nomor_kuitansi,
                'status' => $updated->status,
                'catatan_pptk' => $updated->catatan_pptk,
            ], 'Kuitansi ditolak oleh PPTK dan pagu anggaran telah dipulihkan');
        } catch (ModelNotFoundException $e) {
            return $this->errorResponse('RECEIPT_NOT_FOUND', 'Kuitansi tidak ditemukan.', null, 404);
        } catch (InvalidArgumentException $e) {
            return $this->errorResponse('INVALID_STATE', $e->getMessage(), null, 422);
        } catch (Throwable $e) {
            return $this->serverErrorResponse('PPTK_REJECT_FAILED', $e);
        }
    }
}
