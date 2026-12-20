<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            if (!Schema::hasColumn('products', 'bundle_erp_sales_enabled')) {
                $table->boolean('bundle_erp_sales_enabled')->default(true);
            }
            if (!Schema::hasColumn('products', 'bundle_site_publish_at')) {
                $table->dateTime('bundle_site_publish_at')->nullable()->comment('UTC');
            }
        });
    }

    public function down(): void
    {
        // Keep configured channels and timestamps on rollback.
    }
};
