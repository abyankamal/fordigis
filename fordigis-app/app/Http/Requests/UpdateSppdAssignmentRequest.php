<?php

namespace App\Http\Requests;

use App\Models\SppdPeserta;
use Illuminate\Validation\Rule;

class UpdateSppdAssignmentRequest extends StoreSppdAssignmentRequest
{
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
