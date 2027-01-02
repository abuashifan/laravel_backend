<?php

namespace App\Modules\Tax\Models;

use Illuminate\Database\Eloquent\Model;

/** Isian tambahan dan hasil posting PPh final UMKM untuk satu bulan (`period` = YYYY-MM). */
class TaxUmkmMonth extends Model
{
    public const OPEN = 'open';

    public const POSTED = 'posted';

    /** Sudah dibayar dan dijurnal di luar menu Pajak, jadi Finlite tidak membuat jurnal lagi. */
    public const SETTLED = 'settled';

    protected $connection = 'tenant';

    protected $table = 'tax_umkm_months';

    protected $fillable = [
        'period', 'outside_turnover', 'excluded_turnover', 'withheld_tax', 'note',
        'status', 'due_amount', 'settled_note', 'calculation', 'journal_entry_id', 'posted_by', 'posted_at',
    ];

    protected $attributes = ['outside_turnover' => 0, 'excluded_turnover' => 0, 'withheld_tax' => 0, 'status' => self::OPEN];

    protected $casts = [
        'outside_turnover' => 'float', 'excluded_turnover' => 'float', 'withheld_tax' => 'float',
        'due_amount' => 'float', 'calculation' => 'array', 'journal_entry_id' => 'integer', 'posted_at' => 'datetime',
    ];

    public function isPosted(): bool
    {
        return $this->status === self::POSTED;
    }

    public function isSettled(): bool
    {
        return $this->status === self::SETTLED;
    }
}
