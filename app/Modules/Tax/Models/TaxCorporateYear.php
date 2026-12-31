<?php

namespace App\Modules\Tax\Models;

use Illuminate\Database\Eloquent\Model;

/** Isian tambahan PPh Badan setahun, dan hitungannya setelah diposting. */
class TaxCorporateYear extends Model
{
    public const OPEN = 'open';

    public const POSTED = 'posted';

    protected $connection = 'tenant';

    protected $table = 'tax_corporate_years';

    protected $fillable = [
        'year', 'outside_revenue', 'outside_net_income', 'irregular_income', 'active_months', 'installment_before', 'installment_amount',
        'note', 'status', 'tax_amount', 'payable_amount', 'calculation', 'journal_entry_id', 'posted_by', 'posted_at',
    ];

    protected $attributes = ['outside_revenue' => 0, 'outside_net_income' => 0, 'irregular_income' => 0, 'active_months' => 12, 'status' => self::OPEN];

    protected $casts = [
        'year' => 'integer', 'outside_revenue' => 'float', 'outside_net_income' => 'float', 'irregular_income' => 'float', 'active_months' => 'integer',
        'installment_before' => 'float', 'installment_amount' => 'float', 'tax_amount' => 'float', 'payable_amount' => 'float',
        'calculation' => 'array', 'journal_entry_id' => 'integer', 'posted_at' => 'datetime',
    ];

    public function isPosted(): bool
    {
        return $this->status === self::POSTED;
    }
}
