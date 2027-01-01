<?php

namespace App\Modules\Tax\Models;

use App\Modules\Journal\Models\JournalEntry;
use App\Modules\MasterData\Models\ChartOfAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Setoran pajak ke kas negara untuk satu masa pajak. */
class TaxPayment extends Model
{
    public const PPH_FINAL_UMKM = 'pph_final_umkm';

    public const PPH_21 = 'pph_21';

    public const PPH_23 = 'pph_23';

    public const PPH_4_2 = 'pph_4_2';

    public const PPH_25 = 'pph_25';

    public const PPH_29 = 'pph_29';

    protected $connection = 'tenant';

    protected $table = 'tax_payments';

    protected $fillable = [
        'tax_type', 'period', 'payment_date', 'amount', 'cash_bank_account_id', 'billing_code', 'ntpn',
        'note', 'status', 'journal_entry_id', 'void_reason', 'created_by',
    ];

    protected $casts = ['payment_date' => 'date:Y-m-d', 'amount' => 'float', 'cash_bank_account_id' => 'integer', 'journal_entry_id' => 'integer'];

    public function cashBankAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'cash_bank_account_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }
}
