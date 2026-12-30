<?php

namespace App\Modules\Sales\Models;

use App\Modules\MasterData\Models\ChartOfAccount;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SalesReceiptLine extends Model
{
    use HasFactory;

    protected $connection = 'tenant';

    protected $table = 'sales_receipt_lines';

    protected $guarded = [];

    protected $casts = ['metadata' => 'array', 'withholding_base' => 'float', 'withholding_rate' => 'float', 'withholding_amount' => 'float'];

    public function salesReceipt(): BelongsTo
    {
        return $this->belongsTo(SalesReceipt::class, 'sales_receipt_id');
    }

    public function salesInvoice(): BelongsTo
    {
        return $this->belongsTo(SalesInvoice::class, 'sales_invoice_id');
    }

    public function settlementDiscountAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'settlement_discount_account_id');
    }
}
