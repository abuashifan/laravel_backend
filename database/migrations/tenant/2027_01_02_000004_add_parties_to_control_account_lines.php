<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pemasok atau pelanggan di baris Jurnal Umum dan dokumen kas yang memakai akun utang/piutang usaha.
 *
 * Utang dan piutang yang timbul dari baris itu disimpan sebagai tagihan/faktur bertanda `from_journal`, supaya umur
 * utang, buku pembantu, dan pembayaran memakai jalur yang sama. Pengurangannya disimpan di `journal_settlements`.
 * Hanya menambah kolom dan tabel; baris lama tidak diubah.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    private const LINES = ['journal_entry_lines', 'cash_payment_lines', 'cash_receipt_lines'];

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        $schema->table('chart_of_accounts', fn (Blueprint $table) => $table->string('subsidiary_type', 20)->nullable()->index());

        foreach (self::LINES as $name) {
            $schema->table($name, function (Blueprint $table): void {
                $table->unsignedBigInteger('contact_id')->nullable()->index();
                $table->unsignedBigInteger('vendor_bill_id')->nullable();
                $table->unsignedBigInteger('sales_invoice_id')->nullable();
            });
        }

        foreach (['vendor_bills', 'sales_invoices'] as $name) {
            $schema->table($name, fn (Blueprint $table) => $table->boolean('from_journal')->default(false)->index());
        }

        $schema->create('journal_settlements', function (Blueprint $table): void {
            $table->id();
            $table->string('source_type', 40);
            $table->unsignedBigInteger('source_id');
            $table->string('source_number')->nullable();
            $table->unsignedBigInteger('journal_entry_id')->nullable()->index();
            $table->unsignedBigInteger('contact_id')->index();
            $table->unsignedBigInteger('account_id');
            $table->unsignedBigInteger('vendor_bill_id')->nullable()->index();
            $table->unsignedBigInteger('sales_invoice_id')->nullable()->index();
            $table->date('settlement_date');
            $table->decimal('amount', 18, 2);
            $table->string('description')->nullable();
            $table->string('status', 20)->default('posted')->index();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('voided_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();
            $table->timestamps();
            $table->index(['source_type', 'source_id']);
        });

        $db = DB::connection('tenant');
        foreach ([
            ['payable', 'liability', ['purchase.accounts_payable', 'purchase.payable'], 'vendor_bills', 'ap_account_id'],
            ['receivable', 'asset', ['sales.accounts_receivable', 'sales.receivable'], 'sales_invoices', 'ar_account_id'],
        ] as [$type, $accountType, $keys, $documents, $column]) {
            $ids = $db->table('account_mappings')->whereIn('mapping_key', $keys)->whereNotNull('account_id')->pluck('account_id')
                ->merge($db->table($documents)->whereNotNull($column)->distinct()->pluck($column))
                ->map(fn ($id): int => (int) $id)->unique()->values()->all();
            $db->table('chart_of_accounts')->whereIn('id', $ids)->where('account_type', $accountType)->update(['subsidiary_type' => $type]);
        }
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');
        $schema->dropIfExists('journal_settlements');
        foreach (['vendor_bills', 'sales_invoices'] as $name) {
            $schema->table($name, function (Blueprint $table): void {
                $table->dropIndex(['from_journal']);
                $table->dropColumn('from_journal');
            });
        }
        foreach (self::LINES as $name) {
            $schema->table($name, function (Blueprint $table): void {
                $table->dropIndex(['contact_id']);
                $table->dropColumn(['contact_id', 'vendor_bill_id', 'sales_invoice_id']);
            });
        }
        $schema->table('chart_of_accounts', function (Blueprint $table): void {
            $table->dropIndex(['subsidiary_type']);
            $table->dropColumn('subsidiary_type');
        });
    }
};
