<?php

namespace App\Modules\Tax\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Gaji satu orang dalam satu bulan. */
class TaxPayrollLine extends Model
{
    /** Yang dibayar tunai, yang hanya menambah dasar pajak, dan potongan dari gaji. */
    public const CASH = ['salary', 'allowance', 'bonus'];

    public const NON_CASH = ['insurance', 'in_kind'];

    public const DEDUCTIONS = ['pension', 'zakat', 'other_deduction'];

    public const AMOUNTS = [...self::CASH, ...self::NON_CASH, ...self::DEDUCTIONS, 'excluded_amount'];

    protected $connection = 'tenant';

    protected $table = 'tax_payroll_lines';

    protected $fillable = ['tax_payroll_month_id', 'tax_employee_id', ...self::AMOUNTS, 'days', 'tax_allowance', 'tax', 'calculation'];

    protected $attributes = [
        'salary' => 0, 'allowance' => 0, 'bonus' => 0, 'insurance' => 0, 'in_kind' => 0, 'pension' => 0, 'zakat' => 0, 'other_deduction' => 0, 'excluded_amount' => 0, 'days' => 0,
    ];

    protected $casts = [
        'tax_employee_id' => 'integer', 'salary' => 'float', 'allowance' => 'float', 'bonus' => 'float', 'insurance' => 'float', 'in_kind' => 'float', 'pension' => 'float', 'zakat' => 'float',
        'other_deduction' => 'float', 'excluded_amount' => 'float', 'days' => 'integer', 'tax_allowance' => 'float', 'tax' => 'float', 'calculation' => 'array',
    ];

    public function month(): BelongsTo
    {
        return $this->belongsTo(TaxPayrollMonth::class, 'tax_payroll_month_id');
    }
}
