<?php

namespace App\Modules\Tax\Models;

use Illuminate\Database\Eloquent\Model;

class TaxUmkmYear extends Model
{
    protected $connection = 'tenant';

    protected $table = 'tax_umkm_years';

    protected $fillable = ['year', 'previous_year_turnover', 'deduct_returns'];

    protected $attributes = ['deduct_returns' => false];

    protected $casts = ['year' => 'integer', 'previous_year_turnover' => 'float', 'deduct_returns' => 'boolean'];
}
