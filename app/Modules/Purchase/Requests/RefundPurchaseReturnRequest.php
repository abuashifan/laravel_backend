<?php

namespace App\Modules\Purchase\Requests;

use Illuminate\Foundation\Http\FormRequest;

class RefundPurchaseReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'refund_date' => ['required', 'date'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'cash_bank_account_id' => ['required', 'integer', 'exists:tenant.chart_of_accounts,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
