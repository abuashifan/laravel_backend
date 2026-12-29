<?php

namespace App\Modules\Settings\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tax extends Model
{
    /** Persen dari harga jual, ditambahkan di atas harga. */
    public const METHOD_PERCENT = 'percent';

    /** Tarif/(100+tarif) dari selisih harga jual di atas harga acuan, sudah termasuk di dalam harga. */
    public const METHOD_MARGIN = 'margin_included';

    protected $connection = 'tenant';

    protected $table = 'taxes';

    protected $fillable = ['name', 'method', 'is_default', 'is_active'];

    protected $casts = ['is_default' => 'boolean', 'is_active' => 'boolean'];

    public function usesMargin(): bool
    {
        return $this->method === self::METHOD_MARGIN;
    }

    /** Tarif terbaru lebih dulu. */
    public function rates(): HasMany
    {
        return $this->hasMany(TaxRate::class, 'tax_id')->orderByDesc('effective_from');
    }
}
