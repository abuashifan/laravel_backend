<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Modul Pajak, Fase 6: karyawan, gaji per bulan, dan PPh 21-nya. Bukan modul penggajian. */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        $schema->create('tax_employees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->unique()->constrained('contacts');
            // permanent, monthly, daily, non_employee
            $table->string('kind', 15);
            $table->string('position', 100)->nullable();
            // YYYY-MM. null = sudah bekerja sebelum tahun yang dihitung / masih bekerja.
            $table->string('start_period', 7)->nullable();
            $table->string('last_period', 7)->nullable();
            // employee = dipotong dari gaji, company = diberikan sebagai tunjangan pajak (gross-up).
            $table->string('tax_borne', 10)->default('employee');
            // Hanya bukan pegawai: kode objek pajak di bukti potong.
            $table->string('object_code', 12)->nullable();
            $table->foreignId('expense_account_id')->nullable()->constrained('chart_of_accounts');
            $table->foreignId('department_id')->nullable()->constrained('departments');
            $table->timestamps();
        });

        // Keadaan per tahun pajak. PTKP mengikuti keadaan 1 Januari, jadi tahun tanpa baris memakai tahun terakhir yang ada.
        $schema->create('tax_employee_years', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tax_employee_id')->constrained('tax_employees')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->string('ptkp_status', 4);
            // Gaji tahun ini sebelum memakai Finlite, dari pemberi kerja yang sama.
            $table->unsignedTinyInteger('outside_months')->default(0);
            $table->decimal('outside_gross', 18, 2)->default(0);
            $table->decimal('outside_deductions', 18, 2)->default(0);
            $table->decimal('outside_tax', 18, 2)->default(0);
            // Dari bukti potong BPA1 pemberi kerja sebelumnya di tahun yang sama.
            $table->decimal('prior_net', 18, 2)->default(0);
            $table->decimal('prior_tax', 18, 2)->default(0);
            // Kewajiban pajaknya sendiri mulai/berakhir di tengah tahun (datang/pergi dari Indonesia, meninggal).
            $table->boolean('annualized')->default(false);
            $table->timestamps();
            $table->unique(['tax_employee_id', 'year']);
        });

        $schema->create('tax_payroll_months', function (Blueprint $table) {
            $table->id();
            $table->string('period', 7)->unique();
            $table->string('status', 10)->default('open');
            // full = gaji dan pajaknya, tax_only = pajaknya saja, none = tanpa jurnal.
            $table->string('journal_mode', 10)->nullable();
            $table->foreignId('credit_account_id')->nullable()->constrained('chart_of_accounts');
            $table->date('journal_date')->nullable();
            // Jumlah PPh 21 semua orang bulan itu; negatif bila ada yang kelebihan dipotong.
            $table->decimal('tax_amount', 18, 2)->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->unsignedBigInteger('posted_by')->nullable();
            $table->timestamp('posted_at')->nullable();
            $table->timestamps();
        });

        $schema->create('tax_payroll_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tax_payroll_month_id')->constrained('tax_payroll_months')->cascadeOnDelete();
            $table->foreignId('tax_employee_id')->constrained('tax_employees');
            foreach (['salary', 'allowance', 'bonus', 'insurance', 'in_kind', 'pension', 'zakat', 'other_deduction', 'excluded_amount'] as $column) {
                $table->decimal($column, 18, 2)->default(0);
            }
            $table->unsignedTinyInteger('days')->default(0);
            // Hasil hitungan, diisi saat diposting.
            $table->decimal('tax_allowance', 18, 2)->nullable();
            $table->decimal('tax', 18, 2)->nullable();
            $table->json('calculation')->nullable();
            $table->timestamps();
            $table->unique(['tax_payroll_month_id', 'tax_employee_id']);
        });
    }

    public function down(): void
    {
        foreach (['tax_payroll_lines', 'tax_payroll_months', 'tax_employee_years', 'tax_employees'] as $table) {
            Schema::connection('tenant')->dropIfExists($table);
        }
    }
};
