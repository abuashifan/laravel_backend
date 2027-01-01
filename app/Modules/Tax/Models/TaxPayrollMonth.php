<?php

namespace App\Modules\Tax\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Gaji satu bulan (`period` = YYYY-MM) beserta hasil postingnya. */
class TaxPayrollMonth extends Model
{
    public const OPEN = 'open';

    public const POSTED = 'posted';

    /** Jurnal gaji lengkap, hanya PPh 21-nya, atau tanpa jurnal karena gaji dan pajaknya sudah dicatat sendiri. */
    public const JOURNALS = ['full', 'tax_only', 'none'];

    protected $connection = 'tenant';

    protected $table = 'tax_payroll_months';

    protected $fillable = ['period', 'status', 'journal_mode', 'credit_account_id', 'journal_date', 'tax_amount', 'journal_entry_id', 'posted_by', 'posted_at'];

    protected $attributes = ['status' => self::OPEN];

    protected $casts = ['credit_account_id' => 'integer', 'journal_date' => 'date:Y-m-d', 'tax_amount' => 'float', 'journal_entry_id' => 'integer', 'posted_at' => 'datetime'];

    public function lines(): HasMany
    {
        return $this->hasMany(TaxPayrollLine::class);
    }

    public function isPosted(): bool
    {
        return $this->status === self::POSTED;
    }
}
