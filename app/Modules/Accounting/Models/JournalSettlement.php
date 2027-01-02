<?php

namespace App\Modules\Accounting\Models;

use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\MasterData\Models\Contact;
use App\Modules\Purchase\Models\VendorBill;
use App\Modules\Sales\Models\SalesInvoice;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Utang atau piutang yang berkurang lewat baris Jurnal Umum atau dokumen kas, bukan lewat pembayaran biasa. */
class JournalSettlement extends Model
{
    protected $connection = 'tenant';

    protected $guarded = [];

    protected $casts = ['settlement_date' => 'date', 'amount' => 'float', 'voided_at' => 'datetime'];

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'account_id');
    }

    public function vendorBill(): BelongsTo
    {
        return $this->belongsTo(VendorBill::class, 'vendor_bill_id');
    }

    public function salesInvoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'sales_invoice_id');
    }
}
