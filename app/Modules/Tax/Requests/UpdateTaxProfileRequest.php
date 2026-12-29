<?php

namespace App\Modules\Tax\Requests;

use App\Modules\Tax\Models\TaxProfile;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTaxProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'entity_type' => ['required', Rule::in(TaxProfile::ENTITY_TYPES)],
            'registered_year' => ['nullable', 'integer', 'min:1980', 'max:'.now()->year],
            'income_tax_scheme' => ['required', Rule::in(TaxProfile::SCHEMES)],
            'nitku' => ['nullable', 'digits:22'],
            'signer_name' => ['nullable', 'string', 'max:255'],
            'signer_position' => ['nullable', 'string', 'max:255'],
            'signer_tax_number' => ['nullable', 'digits_between:15,16'],
        ];
    }

    public function attributes(): array
    {
        return [
            'entity_type' => 'bentuk usaha',
            'registered_year' => 'tahun terdaftar NPWP',
            'income_tax_scheme' => 'skema PPh',
            'nitku' => 'NITKU',
            'signer_name' => 'nama penanda tangan',
            'signer_position' => 'jabatan penanda tangan',
            'signer_tax_number' => 'NPWP/NIK penanda tangan',
        ];
    }
}
