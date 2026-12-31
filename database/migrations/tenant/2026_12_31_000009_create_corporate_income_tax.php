<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Modul Pajak, Fase 5: PPh Badan setahun, koreksi fiskal, penyusutan fiskal, dan rugi tahun lalu. */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        // Pilihan pengguna per akun laba rugi. Akun tanpa baris memakai tebakan dari nama dan pemetaannya.
        $schema->create('tax_fiscal_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->unique()->constrained('chart_of_accounts')->cascadeOnDelete();
            // null = diakui pajak apa adanya.
            $table->string('correction_code', 10)->nullable();
            // Bagian akun yang dikoreksi.
            $table->decimal('percent', 5, 2)->default(100);
            $table->timestamps();
        });

        $schema->create('tax_fiscal_assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fixed_asset_id')->unique()->constrained('fixed_assets')->cascadeOnDelete();
            $table->string('fiscal_group', 20);
            $table->string('method', 20)->default('straight_line');
            $table->timestamps();
        });

        // Rugi tahun yang tidak diposting di Finlite. Pemakaian sesudahnya dibaca dari hitungan yang diposting.
        $schema->create('tax_fiscal_losses', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year')->unique();
            $table->decimal('amount', 18, 2);
            $table->decimal('used_before', 18, 2)->default(0);
            $table->timestamps();
        });

        $schema->create('tax_corporate_years', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year')->unique();
            $table->decimal('outside_revenue', 18, 2)->default(0);
            $table->decimal('outside_net_income', 18, 2)->default(0);
            $table->decimal('irregular_income', 18, 2)->default(0);
            $table->unsignedTinyInteger('active_months')->default(12);
            // Angsuran PPh 25 per bulan yang diisi sendiri. null = dari hitungan tahun sebelumnya.
            $table->decimal('installment_before', 18, 2)->nullable();
            $table->decimal('installment_amount', 18, 2)->nullable();
            $table->string('note', 500)->nullable();
            $table->string('status', 10)->default('open');
            $table->decimal('tax_amount', 18, 2)->nullable();
            // Kurang bayar (PPh 29); lebih bayar disimpan negatif.
            $table->decimal('payable_amount', 18, 2)->nullable();
            $table->json('calculation')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->unsignedBigInteger('posted_by')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
        });

        // Koreksi fiskal dan kredit pajak yang tidak bisa dibaca dari pembukuan.
        $schema->create('tax_corporate_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('year')->index();
            $table->string('kind', 10);
            $table->string('code', 10);
            $table->string('description', 255);
            $table->decimal('amount', 18, 2);
            // Hanya kredit pajak: akun tempat pajaknya tercatat, dikreditkan saat diposting.
            $table->foreignId('account_id')->nullable()->constrained('chart_of_accounts');
            $table->string('proof_number', 60)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['tax_corporate_entries', 'tax_corporate_years', 'tax_fiscal_losses', 'tax_fiscal_assets', 'tax_fiscal_accounts'] as $table) {
            Schema::connection('tenant')->dropIfExists($table);
        }
    }
};
