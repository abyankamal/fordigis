<?php

namespace App\Http\Controllers;

use App\Models\SppdAssignment;
use App\Services\SppdAssignmentService;
use App\Services\SppdPdfService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

class SppdAssignmentController extends Controller
{
    public function __construct(
        protected SppdPdfService $pdfService,
        protected SppdAssignmentService $assignmentService
    ) {}

    public function index(): InertiaResponse
    {
        return Inertia::render('SppdAssignments/Index');
    }

    public function create(Request $request): InertiaResponse
    {
        $user = $request->user();
        abort_if(! $this->assignmentService->canMutate($user), 403, 'Anda tidak berwenang membuat penugasan SPPD.');

        return Inertia::render('SppdAssignments/Form', [
            'assignmentId' => null,
        ]);
    }

    public function show(Request $request, int $id): InertiaResponse
    {
        $user = $request->user();
        $assignment = SppdAssignment::findOrFail($id);

        if (! $this->assignmentService->canAccess($user, $assignment)) {
            abort(403, 'Anda tidak berwenang mengakses penugasan SPPD ini.');
        }

        return Inertia::render('SppdAssignments/Show', [
            'assignmentId' => $id,
        ]);
    }

    public function edit(Request $request, int $id): InertiaResponse
    {
        $user = $request->user();
        $assignment = SppdAssignment::findOrFail($id);

        if (! $this->assignmentService->canMutate($user, $assignment)) {
            abort(403, 'Anda tidak berwenang mengubah penugasan SPPD ini.');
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

        if (! $this->assignmentService->canAccess($user, $assignment)) {
            abort(403, 'Anda tidak berwenang mengakses dokumen SPPD ini.');
        }

        $scope = (string) $request->query('scope', 'all');
        if (! in_array($scope, ['pre', 'post', 'all'], true)) {
            $scope = 'all';
        }

        $pdf = $this->pdfService->generateBundle($assignment, $scope);
        $filename = "sppd-{$assignment->id}-{$scope}.pdf";

        $response = $request->boolean('download')
            ? $pdf->download($filename)
            : $pdf->stream($filename);

        return $response->withHeaders([
            'Cache-Control' => 'private, no-store, max-age=0',
            'Pragma' => 'no-cache',
        ]);
    }
}
