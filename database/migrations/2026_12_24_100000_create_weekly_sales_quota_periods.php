<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('warehouse_sales_limit_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rule_id')->constrained('warehouse_sales_limit_rules');
            $table->date('week_start');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->unsignedInteger('rule_version_at_capture');
            $table->string('status', 16);
            $table->dateTime('captured_at')->nullable();
            $table->string('capture_reason', 100)->nullable();
            $table->timestamps();
            $table->unique(['rule_id', 'week_start']);
            $table->index(['rule_id', 'status', 'starts_at', 'ends_at'], 'weekly_quota_period_lookup');
        });
        Schema::create('warehouse_sales_limit_period_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('period_id')->constrained('warehouse_sales_limit_periods');
            // Preserve commercial history even if a catalogue item is removed.
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id');
            $table->unsignedBigInteger('base_quantity');
            $table->dateTime('captured_at');
            $table->string('capture_source', 32);
            $table->timestamps();
            $table->unique(['period_id', 'variant_id']);
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Weekly quota snapshots are audit records. Preserve the tables and use the documented operational rollback procedure.');
    }
};
