<?php

namespace App\Modules\Tax\Models;

use Illuminate\Database\Eloquent\Model;

class TaxEmployeeYear extends Model
{
    protected $connection = 'tenant';

    protected $table = 'tax_employee_years';

    protected $fillable = ['tax_employee_id', 'year', 'ptkp_status', 'outside_months', 'outside_gross', 'outside_deductions', 'outside_tax', 'prior_net', 'prior_tax', 'annualized'];

    protected $attributes = ['outside_months' => 0, 'outside_gross' => 0, 'outside_deductions' => 0, 'outside_tax' => 0, 'prior_net' => 0, 'prior_tax' => 0, 'annualized' => false];

    protected $casts = [
        'year' => 'integer', 'outside_months' => 'integer', 'outside_gross' => 'float', 'outside_deductions' => 'float', 'outside_tax' => 'float',
        'prior_net' => 'float', 'prior_tax' => 'float', 'annualized' => 'boolean',
    ];
}
