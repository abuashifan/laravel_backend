<?php

namespace App\Modules\Sales\Models;

use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\MasterData\Models\Contact;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Uang yang dikembalikan ke pelanggan atas retur penjualan dari faktur yang sudah dibayar. */
class SalesReturnRefund extends Model
{
    protected $connection = 'tenant';

    protected $table = 'sales_return_refunds';

    protected $guarded = [];

    protected $casts = ['refund_date' => 'date', 'voided_at' => 'datetime', 'amount' => 'decimal:2'];

    public function salesReturn(): BelongsTo
    {
        return $this->belongsTo(SalesReturn::class, 'sales_return_id');
    }

    public function salesInvoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'sales_invoice_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'customer_id');
    }

    public function cashBankAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'cash_bank_account_id');
    }
}
