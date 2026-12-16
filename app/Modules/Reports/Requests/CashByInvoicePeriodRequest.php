<?php

namespace App\Modules\Reports\Requests;

use App\Modules\Reports\Requests\Concerns\HasReportDateFilters;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CashByInvoicePeriodRequest extends FormRequest
{
    use HasReportDateFilters;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(['sales', 'purchase'])],
            ...$this->dateFilterRules(required: true),
        ];
    }
}
