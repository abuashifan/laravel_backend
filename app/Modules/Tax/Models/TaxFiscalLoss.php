<?php

namespace App\Modules\Tax\Models;

use Illuminate\Database\Eloquent\Model;

/** Rugi fiskal tahun yang tidak dihitung di Finlite, dan bagian yang sudah dipakai sebelumnya. */
class TaxFiscalLoss extends Model
{
    protected $connection = 'tenant';

    protected $table = 'tax_fiscal_losses';

    protected $fillable = ['year', 'amount', 'used_before'];

    protected $casts = ['year' => 'integer', 'amount' => 'float', 'used_before' => 'float'];
}
