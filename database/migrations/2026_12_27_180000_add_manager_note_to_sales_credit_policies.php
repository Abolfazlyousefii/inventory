<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_credit_policies', function (Blueprint $table) {
            $table->text('manager_note')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('sales_credit_policies')->whereNotNull('manager_note')->exists()) {
            throw new RuntimeException('یادداشت مدیر فروش ثبت شده است. پیش از بازگشت، سوابق را بررسی کنید.');
        }
        Schema::table('sales_credit_policies', fn (Blueprint $table) => $table->dropColumn('manager_note'));
    }
};
