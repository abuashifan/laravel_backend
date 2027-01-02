<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Nomor bukti asli dari luar Finlite, mis. nomor nota atau nomor pesanan marketplace. */
return new class extends Migration
{
    protected $connection = 'tenant';

    private const TABLES = ['sales_invoices', 'sales_receipts', 'cash_receipts', 'cash_payments'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::connection('tenant')->table($table, fn (Blueprint $blueprint) => $blueprint->string('external_reference', 190)->nullable()->index());
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::connection('tenant')->table($table, function (Blueprint $blueprint): void {
                $blueprint->dropIndex(['external_reference']);
                $blueprint->dropColumn('external_reference');
            });
        }
    }
};
