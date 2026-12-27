<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('preinvoice_orders', function (Blueprint $table) {
            // NULL keeps documents submitted before the change on their original path.
            $table->string('sales_stage', 20)->nullable()->index();
            $table->json('sales_terms')->nullable();
            $table->json('sales_history')->nullable();
        });
        Schema::table('invoices', function (Blueprint $table) {
            $table->bigInteger('sales_increase')->default(0);
        });

        if (Schema::hasColumn('permissions', 'key')) {
            DB::table('permissions')->insertOrIgnore([
                'key' => 'page.sales.manager_review', 'name' => 'صف مدیر فروش', 'group' => 'بازرگانی و فروش',
                'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (DB::table('preinvoice_orders')->whereNotNull('sales_stage')->exists()
            || DB::table('invoices')->where('sales_increase', '<>', 0)->exists()) {
            throw new RuntimeException('سفارش‌های روند جدید دارای سوابق مالی هستند. بازگردانی ساختار متوقف شد.');
        }
        Schema::table('preinvoice_orders', function (Blueprint $table) {
            $table->dropIndex(['sales_stage']);
            $table->dropColumn(['sales_stage', 'sales_terms', 'sales_history']);
        });
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('sales_increase'));
    }
};
