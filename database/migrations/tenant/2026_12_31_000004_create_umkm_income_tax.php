<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Modul Pajak, Fase 2: PPh final UMKM dan catatan setoran pajak. */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        // Pilihan pengguna per akun pendapatan. Akun tanpa baris memakai tebakan dari nama dan pemetaannya.
        $schema->create('tax_revenue_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->unique()->constrained('chart_of_accounts')->cascadeOnDelete();
            $table->string('treatment', 20);
            $table->timestamps();
        });

        $schema->create('tax_umkm_years', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year')->unique();
            // null = pakai catatan di Finlite.
            $table->decimal('previous_year_turnover', 18, 2)->nullable();
            $table->boolean('deduct_returns')->default(false);
            $table->timestamps();
        });

        $schema->create('tax_umkm_months', function (Blueprint $table) {
            $table->id();
            $table->string('period', 7)->unique();
            $table->decimal('outside_turnover', 18, 2)->default(0);
            $table->decimal('excluded_turnover', 18, 2)->default(0);
            $table->decimal('withheld_tax', 18, 2)->default(0);
            $table->string('note', 500)->nullable();
            // Hitungan saat diposting. Transaksi yang berubah sesudahnya tampil sebagai selisih.
            $table->string('status', 10)->default('open');
            $table->decimal('due_amount', 18, 2)->nullable();
            $table->json('calculation')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->unsignedBigInteger('posted_by')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
        });

        // Dipakai semua jenis pajak; Fase 2 baru mengisi pph_final_umkm.
        $schema->create('tax_payments', function (Blueprint $table) {
            $table->id();
            $table->string('tax_type', 30);
            $table->string('period', 7);
            $table->date('payment_date');
            $table->decimal('amount', 18, 2);
            $table->foreignId('cash_bank_account_id')->constrained('chart_of_accounts');
            $table->string('billing_code', 20)->nullable();
            $table->string('ntpn', 20)->nullable();
            $table->string('note', 500)->nullable();
            $table->string('status', 10)->default('posted');
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->string('void_reason', 500)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['tax_type', 'period']);
        });
    }

    public function down(): void
    {
        foreach (['tax_payments', 'tax_umkm_months', 'tax_umkm_years', 'tax_revenue_accounts'] as $table) {
            Schema::connection('tenant')->dropIfExists($table);
        }
    }
};
