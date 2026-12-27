<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A direct receipt keeps its legacy invoice_id. A shared receipt belongs
        // to the customer, with zero or more assignments to invoices.
        Schema::table('invoice_payments', function (Blueprint $table) {
            $table->unsignedBigInteger('invoice_id')->nullable()->change();
            $table->uuid('receipt_token')->nullable()->unique();
        });
        Schema::create('invoice_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_payment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->unique(['invoice_payment_id', 'invoice_id'], 'receipt_invoice_unique');
        });
    }

    public function down(): void
    {
        if (DB::table('invoice_payments')->whereNull('invoice_id')->exists()
            || DB::table('invoice_payment_allocations')->exists()) {
            throw new RuntimeException('ابتدا برای دریافت‌های تقسیم‌شده و مبالغ تخصیص‌نیافته تعیین تکلیف کنید.');
        }
        Schema::drop('invoice_payment_allocations');
        Schema::table('invoice_payments', function (Blueprint $table) {
            $table->dropUnique(['receipt_token']);
            $table->dropColumn('receipt_token');
            $table->unsignedBigInteger('invoice_id')->nullable(false)->change();
        });
    }
};
