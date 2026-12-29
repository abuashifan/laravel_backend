<?php

namespace App\Modules\Purchase\Requests;

use App\Shared\Rules\PostableAccount;
use Illuminate\Foundation\Http\FormRequest;

class RefundVendorDepositRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'amount' => ['required', 'numeric', 'gt:0'],
            'refund_date' => ['required', 'date'],
            'cash_bank_account_id' => ['nullable', 'integer', 'exists:tenant.chart_of_accounts,id', new PostableAccount],
            'reason' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
