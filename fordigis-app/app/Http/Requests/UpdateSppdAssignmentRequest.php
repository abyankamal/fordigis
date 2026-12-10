<?php

namespace App\Http\Requests;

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

        return $rules;
    }
}
