<?php

namespace App\Modules\Settings\Models;

use Illuminate\Database\Eloquent\Model;

class TaxRate extends Model
{
    protected $connection = 'tenant';

    protected $table = 'tax_rates';

    protected $fillable = ['tax_id', 'rate', 'effective_from'];

    protected $casts = ['rate' => 'float', 'effective_from' => 'date:Y-m-d'];
}
