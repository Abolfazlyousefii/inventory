<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Only non-receipt credit belongs here. The invoice debit already affects the ledger.
        Schema::create('invoice_customer_credits', function (Blueprint $table) {
            $table->foreignId('invoice_id')->primary()->constrained('invoices')->restrictOnDelete();
            $table->foreignId('customer_id')->index()->constrained('customers')->restrictOnDelete();
            $table->unsignedBigInteger('amount');
            $table->foreignId('applied_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('invoice_customer_credits')->exists()) {
            throw new RuntimeException('ابتدا تخصیص‌های بستانکاری ثبت‌شده برای فاکتورها را تعیین تکلیف کنید.');
        }
        Schema::drop('invoice_customer_credits');
    }
};
