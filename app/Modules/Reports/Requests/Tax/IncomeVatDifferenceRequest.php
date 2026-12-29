<?php

namespace App\Modules\Reports\Requests\Tax;

use App\Modules\Reports\Requests\Concerns\HasReportDateFilters;
use App\Modules\Reports\Services\Tax\IncomeVatDifferenceService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IncomeVatDifferenceRequest extends FormRequest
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
            'line' => [Rule::requiredIf($this->routeIs('reports.tax.income-vat-difference.documents')), Rule::in(IncomeVatDifferenceService::LINES_WITH_DOCUMENTS)],
        ];
    }
}
