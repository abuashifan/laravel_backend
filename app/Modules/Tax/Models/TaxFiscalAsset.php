<?php

namespace App\Modules\Tax\Models;

use Illuminate\Database\Eloquent\Model;

/** Kelompok harta dan metode penyusutan menurut pajak untuk satu aset tetap. */
class TaxFiscalAsset extends Model
{
    public const STRAIGHT_LINE = 'straight_line';

    public const DECLINING = 'declining_balance';

    public const METHODS = [self::STRAIGHT_LINE, self::DECLINING];

    /** Tanah dan harta yang tidak disusutkan. */
    public const NONE = 'none';

    public const BUILDINGS = ['building_permanent', 'building_temporary'];

    public const GROUPS = ['group_1', 'group_2', 'group_3', 'group_4', ...self::BUILDINGS, self::NONE];

    protected $connection = 'tenant';

    protected $table = 'tax_fiscal_assets';

    protected $fillable = ['fixed_asset_id', 'fiscal_group', 'method'];

    protected $casts = ['fixed_asset_id' => 'integer'];
}
