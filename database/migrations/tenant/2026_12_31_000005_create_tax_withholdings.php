<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Modul Pajak, Fase 3: pemotongan PPh di Kas Keluar dan Penerimaan Penjualan. */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        foreach (['cash_payment_lines', 'sales_receipt_lines'] as $name) {
            $schema->table($name, function (Blueprint $table) {
                // Kode di katalog aturan pusat (tax_rules.code). Kosong = tanpa pemotongan.
                $table->string('withholding_code', 60)->nullable();
                $table->decimal('withholding_base', 18, 2)->nullable();
                $table->decimal('withholding_rate', 8, 4)->nullable();
                $table->decimal('withholding_amount', 18, 2)->default(0);
            });
        }
        $schema->table('sales_invoices', fn (Blueprint $table) => $table->decimal('withheld_amount', 18, 2)->default(0));

        // Satu baris per bukti potong, dibuat saat dokumennya diposting.
        $schema->create('tax_withholdings', function (Blueprint $table) {
            $table->id();
            // made = kita memotong, received = pelanggan memotong kita.
            $table->string('direction', 10);
            $table->string('tax_type', 30);
            $table->string('rule_code', 60);
            $table->string('rule_name');
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->nullOnDelete();
            // Disalin saat posting, supaya bukti lama tidak ikut berubah bila kontaknya diubah.
            $table->string('contact_name');
            $table->string('contact_tax_number', 100)->nullable();
            $table->date('withheld_on');
            $table->string('period', 7);
            $table->decimal('base_amount', 18, 2);
            $table->decimal('rate', 8, 4);
            $table->decimal('tax_amount', 18, 2);
            $table->string('source_type', 30);
            $table->unsignedBigInteger('source_id');
            $table->string('source_number');
            $table->foreignId('sales_invoice_id')->nullable()->constrained('sales_invoices')->nullOnDelete();
            $table->string('description')->nullable();
            $table->string('proof_number', 60)->nullable();
            $table->date('proof_date')->nullable();
            $table->string('status', 10)->default('posted');
            $table->timestamps();

            $table->index(['direction', 'period', 'tax_type']);
            $table->index(['source_type', 'source_id']);
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');
        $schema->dropIfExists('tax_withholdings');
        $schema->table('sales_invoices', fn (Blueprint $table) => $table->dropColumn('withheld_amount'));
        foreach (['cash_payment_lines', 'sales_receipt_lines'] as $name) {
            $schema->table($name, fn (Blueprint $table) => $table->dropColumn(['withholding_code', 'withholding_base', 'withholding_rate', 'withholding_amount']));
        }
    }
};
