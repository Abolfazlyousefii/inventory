<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_open_account_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('changed_by')->constrained('users')->restrictOnDelete();
            $table->boolean('allowed');
            $table->timestamp('created_at');
            $table->index(['customer_id', 'id'], 'open_account_customer_history');
        });
    }

    public function down(): void
    {
        if (DB::table('sales_open_account_permissions')->exists()) {
            throw new RuntimeException('برای حفظ سابقهٔ مجوزهای فروش حساب‌باز، ابتدا سوابق را بررسی کنید.');
        }
        Schema::dropIfExists('sales_open_account_permissions');
    }
};
