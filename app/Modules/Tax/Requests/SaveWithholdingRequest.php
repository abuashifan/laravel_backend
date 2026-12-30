<?php

namespace App\Modules\Tax\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** Isian bukti potong PPh; aturannya menurut nama rute. */
class SaveWithholdingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return match ($this->route()?->getName()) {
            'tax.withholding.proof' => [
                'proof_number' => ['present', 'nullable', 'string', 'max:60'],
                'proof_date' => ['present', 'nullable', 'date_format:Y-m-d'],
            ],
            'tax.withholding.object' => ['tax_object_code' => ['required', 'string', 'regex:/^\d{2}-\d{3}-\d{2}$/']],
            'tax.withholding.pay' => SaveUmkmRequest::paymentRules((string) $this->route('period')),
            default => ['reason' => ['required', 'string', 'max:500']],
        };
    }

    public function attributes(): array
    {
        return ['proof_number' => 'nomor bukti potong', 'proof_date' => 'tanggal bukti potong', 'tax_object_code' => 'kode objek pajak'] + (new SaveUmkmRequest)->attributes();
    }
}
