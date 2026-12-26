<?php

namespace App\Modules\Reports\Requests;

use App\Modules\Reports\Requests\Concerns\HasReportDateFilters;
use Illuminate\Foundation\Http\FormRequest;

class InvoiceSettlementSummaryRequest extends FormRequest
{
    use HasReportDateFilters;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            ...$this->dateFilterRules(required: true),
            'as_of' => ['nullable', 'date'],
        ];
    }
}
