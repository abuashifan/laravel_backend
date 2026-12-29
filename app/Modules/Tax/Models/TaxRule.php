<?php

namespace App\Modules\Tax\Models;

use Illuminate\Database\Eloquent\Model;

/** Aturan pajak bertanggal di database pusat: satu perubahan berlaku untuk semua client. */
class TaxRule extends Model
{
    protected $fillable = [
        'code', 'category', 'name', 'value', 'unit', 'conditions',
        'effective_from', 'source', 'reviewed_at',
    ];

    protected $casts = [
        'value' => 'float',
        'conditions' => 'array',
        'effective_from' => 'date:Y-m-d',
        'reviewed_at' => 'datetime',
    ];
}
