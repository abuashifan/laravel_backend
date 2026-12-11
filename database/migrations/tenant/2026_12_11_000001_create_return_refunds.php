<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengembalian dana retur: uang yang keluar ke pelanggan (retur penjualan) atau masuk dari pemasok
 * (retur pembelian) ketika faktur/tagihan sudah dibayar sehingga nilai retur melebihi sisa tagihan.
 * Satu baris = satu pergerakan kas/bank yang punya jurnal sendiri dan bisa dibatalkan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_return_refunds', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sales_return_id');
            $table->unsignedBigInteger('sales_invoice_id');
            $table->unsignedBigInteger('customer_id');
            $table->date('refund_date');
            $table->decimal('amount', 18, 2);
            $table->unsignedBigInteger('cash_bank_account_id');
            $table->string('status', 30)->default('posted');
            $table->unsignedBigInteger('journal_entry_id')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();
            $table->timestamps();

            $table->index('sales_return_id');
            $table->index('sales_invoice_id');
            $table->index(['customer_id', 'refund_date']);
        });

        Schema::create('purchase_return_refunds', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('purchase_return_id');
            $table->unsignedBigInteger('vendor_bill_id');
            $table->unsignedBigInteger('vendor_id');
            $table->date('refund_date');
            $table->decimal('amount', 18, 2);
            $table->unsignedBigInteger('cash_bank_account_id');
            $table->string('status', 30)->default('posted');
            $table->unsignedBigInteger('journal_entry_id')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();
            $table->timestamps();

            $table->index('purchase_return_id');
            $table->index('vendor_bill_id');
            $table->index(['vendor_id', 'refund_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_return_refunds');
        Schema::dropIfExists('sales_return_refunds');
    }
};
