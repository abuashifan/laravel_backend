<?php

namespace App\Modules\Sales\Requests;

use App\Shared\Rules\PostableAccount;

class RefundCustomerDepositRequest extends SalesActionRequest
{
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
