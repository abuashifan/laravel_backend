<?php

namespace App\Modules\Settings\Requests;

use Illuminate\Validation\Rule;

class UpdateTaxRequest extends StoreTaxRequest
{
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:100', Rule::unique('tenant.taxes', 'name')->ignore((int) $this->route('id'))],
            'is_default' => ['sometimes', 'boolean'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
