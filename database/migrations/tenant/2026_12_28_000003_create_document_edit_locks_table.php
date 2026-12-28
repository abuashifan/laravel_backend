<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->create('document_edit_locks', function (Blueprint $table) {
            $table->id();
            // Alamat API dokumennya, mis. `sales/invoices`.
            $table->string('resource', 60);
            $table->unsignedBigInteger('document_id');
            $table->unsignedBigInteger('user_id');
            $table->string('user_name');
            $table->string('token', 40);
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->unique(['resource', 'document_id']);
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->dropIfExists('document_edit_locks');
    }
};
