<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->unsignedBigInteger('site_credit_applied')->nullable();
        });
        Schema::table('invoice_payments', function (Blueprint $table) {
            $table->string('site_receipt_reference', 190)->nullable()->unique();
            $table->unsignedBigInteger('site_allocated_amount')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoice_payments', function (Blueprint $table) {
            $table->dropUnique(['site_receipt_reference']);
            $table->dropColumn(['site_receipt_reference', 'site_allocated_amount']);
        });
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn('site_credit_applied');
        });
    }
};
