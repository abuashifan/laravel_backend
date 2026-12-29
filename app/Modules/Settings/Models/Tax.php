<?php

namespace App\Modules\Settings\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tax extends Model
{
    protected $connection = 'tenant';

    protected $table = 'taxes';

    protected $fillable = ['name', 'is_default', 'is_active'];

    protected $casts = ['is_default' => 'boolean', 'is_active' => 'boolean'];

    /** Tarif terbaru lebih dulu. */
    public function rates(): HasMany
    {
        return $this->hasMany(TaxRate::class, 'tax_id')->orderByDesc('effective_from');
    }
}
