<?php

namespace App\Modules\Tax\Models;

use Illuminate\Database\Eloquent\Model;

/** Satu lapisan tabel tarif (TER atau Pasal 17) di database pusat, bertanggal seperti `TaxRule`. */
class TaxBracket extends Model
{
    protected $fillable = ['code', 'effective_from', 'above', 'up_to', 'rate', 'source', 'reviewed_at'];

    protected $casts = ['effective_from' => 'date:Y-m-d', 'above' => 'float', 'up_to' => 'float', 'rate' => 'float', 'reviewed_at' => 'datetime'];
}
