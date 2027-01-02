<?php

namespace App\Modules\Purchase\Models;

use App\Modules\Journal\Models\JournalEntry;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\MasterData\Models\Contact;
use App\Modules\MasterData\Models\PaymentTerm;
use App\Shared\Exceptions\ApiException;
use Database\Factories\Tenant\VendorBillFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class VendorBill extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected static function newFactory()
    {
        return VendorBillFactory::new();
    }

    protected $connection = 'tenant';

    protected $table = 'vendor_bills';

    protected $guarded = [];

    /**
     * Uang yang sudah diterima kembali dari pemasok atas retur (pengembalian dana) harus tetap tertutup oleh
     * kelebihan bayar tagihan ini (dibayar + potongan + retur - total). Membatalkan pembayaran atau retur lain
     * yang membuat kelebihan bayar lebih kecil dari uang yang sudah diterima kembali ditolak, supaya saldo
     * pemasok tidak menyimpang dari saldo tagihan. Pengembalian dananya dibatalkan lebih dulu.
     */
    protected static function booted(): void
    {
        static::saving(function (self $bill): void {
            if (! $bill->exists || ! $bill->isDirty(['paid_amount', 'returned_amount', 'settlement_discount_amount'])) {
                return;
            }
            $refunded = (float) PurchaseReturnRefund::query()->where('vendor_bill_id', $bill->id)->where('status', 'posted')->sum('amount');
            $overpaid = max(0.0, (float) $bill->paid_amount + (float) $bill->settlement_discount_amount + (float) $bill->returned_amount - (float) $bill->grand_total);
            if ($refunded > 0 && $overpaid + 0.004 < $refunded) {
                throw ApiException::make('TRANSACTION_HAS_DEPENDENCY', 'Pengembalian dana retur pada tagihan ini harus dibatalkan lebih dulu, karena perubahan ini membuat uang yang sudah diterima kembali melebihi kelebihan bayar.', 422);
            }
        });
    }

    protected $casts = [
        'bill_date' => 'date',
        'due_date' => 'date',
        'is_taxable' => 'boolean',
        'from_journal' => 'boolean',
        'tax_included' => 'boolean',
        'metadata' => 'array',
        'ap_account_id' => 'integer',
        'approved_at' => 'datetime',
        'posted_at' => 'datetime',
        'voided_at' => 'datetime',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(VendorBillLine::class, 'vendor_bill_id')->orderBy('sort_order');
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'vendor_id');
    }

    public function purchaseOrder(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function goodsReceipt(): BelongsTo
    {
        return $this->belongsTo(GoodsReceipt::class, 'goods_receipt_id');
    }

    public function paymentTerm(): BelongsTo
    {
        return $this->belongsTo(PaymentTerm::class, 'payment_term_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }

    public function apAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'ap_account_id');
    }
}
