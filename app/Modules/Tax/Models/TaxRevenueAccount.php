<?php

namespace App\Modules\Tax\Models;

use Illuminate\Database\Eloquent\Model;

/** Perlakuan satu akun pendapatan dalam hitungan omzet PPh final. */
class TaxRevenueAccount extends Model
{
    public const TURNOVER = 'turnover';

    public const RETURNS = 'returns';

    public const DISCOUNTS = 'discounts';

    /** Sudah kena PPh final tersendiri, mis. sewa tanah/bangunan. */
    public const OTHER_FINAL = 'other_final';

    /** Bukan hasil usaha, mis. bunga bank. */
    public const NOT_TURNOVER = 'not_turnover';

    public const TREATMENTS = [self::TURNOVER, self::RETURNS, self::DISCOUNTS, self::OTHER_FINAL, self::NOT_TURNOVER];

    protected $connection = 'tenant';

    protected $table = 'tax_revenue_accounts';

    protected $fillable = ['account_id', 'treatment'];

    protected $casts = ['account_id' => 'integer'];
}
