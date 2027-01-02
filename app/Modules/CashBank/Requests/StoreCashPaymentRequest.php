<?php

namespace App\Modules\CashBank\Requests;

use App\Shared\Rules\PostableAccount;
use App\Shared\TransactionLifecycle\ExternalReferenceCheck;
use Illuminate\Foundation\Http\FormRequest;

class StoreCashPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'payment_date' => ['required', 'date'],
            'cash_bank_account_id' => ['required', 'exists:tenant.chart_of_accounts,id', new PostableAccount],
            'contact_id' => ['nullable', 'exists:tenant.contacts,id'],
            'currency_code' => ['nullable', 'string', 'size:3'],
            'exchange_rate' => ['nullable', 'numeric', 'gt:0'],
            'amount' => ['required', 'numeric', 'gt:0'],
            ...ExternalReferenceCheck::rules(),
            'notes' => ['nullable', 'string'],
            'lines' => ['nullable', 'array', 'min:1'],
            'lines.*.account_id' => ['required_with:lines', 'exists:tenant.chart_of_accounts,id', new PostableAccount],
            'lines.*.amount' => ['required_with:lines', 'numeric', 'gt:0'],
            'lines.*.description' => ['nullable', 'string'],
            'lines.*.department_id' => ['nullable', 'integer'],
            'lines.*.project_id' => ['nullable', 'integer'],
            'lines.*.contact_id' => ['nullable', 'integer'],
            'lines.*.vendor_bill_id' => ['nullable', 'integer'],
            'lines.*.sales_invoice_id' => ['nullable', 'integer'],
            'lines.*.line_order' => ['nullable', 'integer', 'min:1'],
            'lines.*.withholding_code' => ['nullable', 'string', 'max:60'],
            'lines.*.withholding_base' => ['nullable', 'numeric', 'gt:0'],
            'metadata' => ['nullable', 'array'],
        ];
    }
}
