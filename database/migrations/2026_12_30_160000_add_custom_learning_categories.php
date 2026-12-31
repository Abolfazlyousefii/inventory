<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('learning_categories', function (Blueprint $table): void {
            $table->boolean('is_custom')->default(false)->after('sidebar_key');
            $table->index(['is_custom', 'is_active'], 'learning_categories_custom_active_idx');
        });

        // Existing records without a recognized sidebar key are legacy data
        // (including old product categories), not educational categories.
        // Preserve them and their courses, but keep them out of the catalogue.
        DB::table('learning_categories')
            ->whereNull('sidebar_key')
            ->update(['is_custom' => false, 'is_active' => false]);

        DB::table('learning_categories')
            ->whereNotNull('sidebar_key')
            ->whereNotIn('sidebar_key', ['products', 'warehouse', 'sales', 'finance', 'personnel', 'config'])
            ->update(['sidebar_key' => null, 'is_custom' => false, 'is_active' => false]);
    }

    public function down(): void
    {
        Schema::table('learning_categories', function (Blueprint $table): void {
            $table->dropIndex('learning_categories_custom_active_idx');
            $table->dropColumn('is_custom');
        });
    }
};
