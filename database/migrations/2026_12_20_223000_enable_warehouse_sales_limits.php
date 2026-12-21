<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('warehouse_sales_limit_rules', 'enabled_at')) {
            Schema::table('warehouse_sales_limit_rules', function (Blueprint $table) {
                // Existing plans stay inactive until reviewed and explicitly enabled.
                $table->dateTime('enabled_at')->nullable()->index();
            });
        }
        if (!Schema::hasColumn('preinvoice_orders', 'sales_limit_submitted_at')) {
            Schema::table('preinvoice_orders', function (Blueprint $table) {
                $table->dateTime('sales_limit_submitted_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::table('preinvoice_orders', function (Blueprint $table) {
            $table->dropColumn('sales_limit_submitted_at');
        });
        Schema::table('warehouse_sales_limit_rules', function (Blueprint $table) {
            $table->dropColumn('enabled_at');
        });
    }
};
