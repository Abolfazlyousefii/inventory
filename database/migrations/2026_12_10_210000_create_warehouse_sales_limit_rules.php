<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('warehouse_sales_limit_rules', function (Blueprint $table) {
            $table->id(); $table->uuid('request_key')->unique();
            $table->string('target_name'); $table->json('settings'); $table->json('snapshot');
            $table->unsignedInteger('version')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('archived_at')->nullable()->index(); $table->timestamps();
        });
        Schema::create('warehouse_sales_limit_revisions', function (Blueprint $table) {
            $table->id(); $table->foreignId('rule_id')->constrained('warehouse_sales_limit_rules');
            $table->unsignedInteger('version'); $table->string('action',20);
            $table->json('settings'); $table->json('snapshot');
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at'); $table->unique(['rule_id','version']);
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('warehouse_sales_limit_revisions');
        Schema::dropIfExists('warehouse_sales_limit_rules');
    }
};
