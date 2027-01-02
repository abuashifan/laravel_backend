<?php

namespace App\Modules\Sales\Models;

use App\Modules\Journal\Models\JournalEntry;
use App\Modules\MasterData\Models\ChartOfAccount;
use App\Modules\MasterData\Models\Contact;
use App\Modules\MasterData\Models\PaymentTerm;
use App\Shared\Exceptions\ApiException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class SalesInvoice extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $connection = 'tenant';

    protected $table = 'sales_invoices';

    protected $guarded = [];

    /**
     * Uang yang sudah dikembalikan ke pelanggan atas retur (pengembalian dana) harus tetap tertutup oleh
     * kelebihan bayar faktur ini (dibayar + potongan + retur - total). Membatalkan pembayaran atau retur lain
     * yang membuat kelebihan bayar lebih kecil dari uang yang sudah dikembalikan ditolak, supaya saldo
     * pelanggan tidak menyimpang dari saldo faktur. Pengembalian dananya dibatalkan lebih dulu.
     */
    protected static function booted(): void
    {
        static::saving(function (self $invoice): void {
            if (! $invoice->exists || ! $invoice->isDirty(['paid_amount', 'returned_amount', 'settlement_discount_amount', 'withheld_amount'])) {
                return;
            }
            $refunded = (float) SalesReturnRefund::query()->where('sales_invoice_id', $invoice->id)->where('status', 'posted')->sum('amount');
            $overpaid = max(0.0, (float) $invoice->paid_amount + (float) $invoice->settlement_discount_amount + (float) $invoice->withheld_amount + (float) $invoice->returned_amount - (float) $invoice->grand_total);
            if ($refunded > 0 && $overpaid + 0.004 < $refunded) {
                throw ApiException::make('TRANSACTION_HAS_DEPENDENCY', 'Pengembalian dana retur pada faktur ini harus dibatalkan lebih dulu, karena perubahan ini membuat uang yang sudah dikembalikan melebihi kelebihan bayar.', 422);
            }
        });
    }

    protected $casts = [
        'invoice_date' => 'date',
        'due_date' => 'date',
        'is_taxable' => 'boolean',
        'from_journal' => 'boolean',
        'tax_included' => 'boolean',
        'metadata' => 'array',
        'approved_at' => 'datetime',
        'posted_at' => 'datetime',
        'voided_at' => 'datetime',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(SalesInvoiceLine::class, 'sales_invoice_id')->orderBy('sort_order');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'customer_id');
    }

    public function arAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'ar_account_id');
    }

    public function salesOrder(): BelongsTo
    {
        return $this->belongsTo(SalesOrder::class, 'sales_order_id');
    }

    public function deliveryOrder(): BelongsTo
    {
        return $this->belongsTo(DeliveryOrder::class, 'delivery_order_id');
    }

    public function proformaInvoice(): BelongsTo
    {
        return $this->belongsTo(ProformaInvoice::class, 'proforma_invoice_id');
    }

    public function paymentTerm(): BelongsTo
    {
        return $this->belongsTo(PaymentTerm::class, 'payment_term_id');
    }

    public function journalEntry(): BelongsTo
    {
        return $this->belongsTo(JournalEntry::class, 'journal_entry_id');
    }
}
