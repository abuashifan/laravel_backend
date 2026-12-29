<?php

namespace App\Modules\MasterData\Models;

use Illuminate\Database\Eloquent\Model;

/** Harga acuan bertanggal untuk PPN yang dihitung dari selisih harga (mis. HJE LPG 3 kg). */
class ProductReferencePrice extends Model
{
    protected $connection = 'tenant';

    protected $table = 'product_reference_prices';

    protected $fillable = ['product_id', 'price', 'effective_from'];

    protected $casts = ['product_id' => 'integer', 'price' => 'float', 'effective_from' => 'date:Y-m-d'];
}
