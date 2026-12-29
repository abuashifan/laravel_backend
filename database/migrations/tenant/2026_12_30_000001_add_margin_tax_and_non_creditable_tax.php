<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const SALES = ['sales_quotations' => 'sales_quotation_lines', 'sales_orders' => 'sales_order_lines', 'proforma_invoices' => 'proforma_invoice_lines', 'sales_invoices' => 'sales_invoice_lines'];

    private const PURCHASE = ['purchase_orders' => 'purchase_order_lines', 'vendor_bills' => 'vendor_bill_lines'];

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        $schema->table('taxes', function (Blueprint $table) {
            // percent = persen dari harga, di atas harga. margin_included = tarif/(100+tarif) dari selisih harga
            // jual di atas harga acuan, sudah termasuk di dalam harga (LPG 3 kg, PMK 62/2022).
            $table->string('method', 30)->default('percent');
        });
        $schema->table('products', function (Blueprint $table) {
            $table->unsignedBigInteger('tax_id')->nullable();
        });
        // Harga acuan bertanggal: HJE untuk agen LPG, harga jual agen untuk pangkalan.
        $schema->create('product_reference_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->decimal('price', 18, 2);
            $table->date('effective_from');
            $table->timestamps();

            $table->unique(['product_id', 'effective_from']);
        });

        foreach (self::SALES as $header => $lines) {
            $schema->table($header, function (Blueprint $table) {
                // DPP bila berbeda dari subtotal; null = sama dengan subtotal setelah diskon.
                $table->decimal('tax_base_total', 18, 2)->nullable();
            });
            $schema->table($lines, function (Blueprint $table) {
                $table->decimal('tax_reference_price', 18, 2)->nullable();
                $table->decimal('tax_base_amount', 18, 2)->nullable();
            });
        }
        foreach (self::PURCHASE as $header => $lines) {
            // PPN pembelian yang tidak bisa dikreditkan sudah termasuk di nilai baris; kolom ini hanya mencatat besarnya.
            $schema->table($header, function (Blueprint $table) {
                $table->decimal('non_creditable_tax_total', 18, 2)->default(0);
            });
            $schema->table($lines, function (Blueprint $table) {
                $table->decimal('non_creditable_tax_amount', 18, 2)->default(0);
            });
        }

        if (! DB::connection('tenant')->table('taxes')->where('name', 'PPN LPG 3 kg')->exists()) {
            $now = now();
            $taxId = DB::connection('tenant')->table('taxes')->insertGetId([
                'name' => 'PPN LPG 3 kg', 'method' => 'margin_included', 'is_default' => false, 'is_active' => false, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::connection('tenant')->table('tax_rates')->insert([
                'tax_id' => $taxId, 'rate' => 1.1, 'effective_from' => '2022-04-01', 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');
        foreach (self::PURCHASE as $header => $lines) {
            $schema->table($header, fn (Blueprint $table) => $table->dropColumn('non_creditable_tax_total'));
            $schema->table($lines, fn (Blueprint $table) => $table->dropColumn('non_creditable_tax_amount'));
        }
        foreach (self::SALES as $header => $lines) {
            $schema->table($header, fn (Blueprint $table) => $table->dropColumn('tax_base_total'));
            $schema->table($lines, fn (Blueprint $table) => $table->dropColumn(['tax_reference_price', 'tax_base_amount']));
        }
        $schema->dropIfExists('product_reference_prices');
        $schema->table('products', fn (Blueprint $table) => $table->dropColumn('tax_id'));
        DB::connection('tenant')->table('taxes')->where('method', 'margin_included')->delete();
        $schema->table('taxes', fn (Blueprint $table) => $table->dropColumn('method'));
    }
};
