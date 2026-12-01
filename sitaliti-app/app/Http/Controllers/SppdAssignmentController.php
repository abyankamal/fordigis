<?php

namespace App\Http\Controllers;

use App\Models\SppdAssignment;
use App\Services\SppdPdfService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

class SppdAssignmentController extends Controller
{
    public function __construct(
        protected SppdPdfService $pdfService
    ) {}

    public function index(): InertiaResponse
    {
        return Inertia::render('SppdAssignments/Index');
    }

    public function create(Request $request): InertiaResponse
    {
        $user = $request->user();
        abort_if(! $user || $user->isReadOnlyRole(), 403, 'Role Anda hanya memiliki akses monitoring.');

        return Inertia::render('SppdAssignments/Form', [
            'assignmentId' => null,
        ]);
    }

    public function show(Request $request, int $id): InertiaResponse
    {
        $user = $request->user();
        $assignment = SppdAssignment::findOrFail($id);

        if (! $user || (! $user->isSkpdWide() && (int) $assignment->unit_kerja_id !== (int) $user->unit_kerja_id)) {
            abort(403, 'Anda tidak berwenang mengakses penugasan SPPD unit kerja lain.');
        }

        return Inertia::render('SppdAssignments/Show', [
            'assignmentId' => $id,
        ]);
    }

    public function edit(Request $request, int $id): InertiaResponse
    {
        $user = $request->user();
        abort_if(! $user || $user->isReadOnlyRole(), 403, 'Role Anda hanya memiliki akses monitoring.');

        $assignment = SppdAssignment::findOrFail($id);
        if (! $user->canInputCrossUnit() && (int) $assignment->unit_kerja_id !== (int) $user->unit_kerja_id) {
            abort(403, 'Anda tidak berwenang mengubah penugasan SPPD unit kerja lain.');
        }

        return Inertia::render('SppdAssignments/Form', [
            'assignmentId' => $id,
        ]);
    }

    /**
     * Mengalirkan atau mengunduh PDF SPPD F4 siap tanda tangan basah.
     */
    public function pdf(Request $request, int $id): Response
    {
        $user = $request->user();
        $assignment = SppdAssignment::findOrFail($id);

        if (! $user || (! $user->isSkpdWide() && (int) $assignment->unit_kerja_id !== (int) $user->unit_kerja_id)) {
            abort(403, 'Anda tidak berwenang mengakses dokumen SPPD unit kerja lain.');
        }

        $scope = (string) $request->query('scope', 'all');
        if (! in_array($scope, ['pre', 'post', 'all'], true)) {
            $scope = 'all';
        }

        $pdf = $this->pdfService->generateBundle($assignment, $scope);
        $filename = "sppd-{$assignment->id}-{$scope}.pdf";

        if ($request->boolean('download')) {
            return $pdf->download($filename);
        }

        return $pdf->stream($filename);
    }
}
