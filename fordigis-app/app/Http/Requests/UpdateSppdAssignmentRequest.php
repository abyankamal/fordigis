<?php

namespace App\Http\Requests;

use App\Models\SppdAssignment;
use App\Models\SppdPeserta;
use App\Services\SppdAssignmentService;
use Illuminate\Validation\Rule;

class UpdateSppdAssignmentRequest extends StoreSppdAssignmentRequest
{
    public function authorize(): bool
    {
        $assignmentId = (int) $this->route('id');
        $assignment = $assignmentId > 0 ? SppdAssignment::find($assignmentId) : null;

        if (! $assignment) {
            return true;
        }

        return app(SppdAssignmentService::class)->canMutate($this->user(), $assignment);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = parent::rules();
        $rules['status'] = ['nullable', 'string', Rule::in(['DRAFT', 'TERBIT', 'SELESAI'])];

        $assignmentId = (int) $this->route('id');
        $existingPegawaiIds = $assignmentId > 0
            ? SppdPeserta::where('sppd_assignment_id', $assignmentId)
                ->pluck('pegawai_id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];

        $rules['peserta.*.pegawai_id'] = [
            'required',
            'integer',
            Rule::exists('pegawai', 'id')->where(function ($query) use ($existingPegawaiIds) {
                $query->where(function ($q) use ($existingPegawaiIds) {
                    $q->where('is_active', true);
                    if (! empty($existingPegawaiIds)) {
                        $q->orWhereIn('id', $existingPegawaiIds);
                    }
                });
            }),
            'distinct',
        ];

        return $rules;
    }
}
