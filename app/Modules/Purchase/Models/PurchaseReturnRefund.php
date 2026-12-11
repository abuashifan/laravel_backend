<?php

namespace App\Modules\Purchase\Models;

use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\MasterData\Models\Contact;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Uang yang diterima kembali dari pemasok atas retur pembelian dari tagihan yang sudah dibayar. */
class PurchaseReturnRefund extends Model
{
    protected $connection = 'tenant';

    protected $table = 'purchase_return_refunds';

    protected $guarded = [];

    protected $casts = ['refund_date' => 'date', 'voided_at' => 'datetime', 'amount' => 'decimal:2'];

    public function purchaseReturn(): BelongsTo
    {
        return $this->belongsTo(PurchaseReturn::class, 'purchase_return_id');
    }

    public function vendorBill(): BelongsTo
    {
        return $this->belongsTo(VendorBill::class, 'vendor_bill_id');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'vendor_id');
    }

    public function cashBankAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'cash_bank_account_id');
    }
}
