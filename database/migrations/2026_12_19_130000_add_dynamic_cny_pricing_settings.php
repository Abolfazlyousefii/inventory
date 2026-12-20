<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('cny_pricing_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('formula_version')->default(0);
            $table->json('settings');
            $table->json('previous_settings');
            $table->unsignedBigInteger('activated_by');
            $table->timestamps();
        });
        Schema::create('cny_pricing_runs', function (Blueprint $table) {
            $table->id();
            $table->string('reason', 30);
            $table->string('scheduled_key', 90)->nullable()->unique();
            $table->string('scheduled_minute', 16)->nullable()->unique();
            $table->unsignedBigInteger('settings_version');
            $table->unsignedBigInteger('formula_version');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->unsignedBigInteger('rate_id')->nullable();
            $table->unsignedBigInteger('rate_rial')->nullable();
            $table->timestamp('rate_quoted_at')->nullable();
            $table->timestamp('fetched_at')->nullable();
            $table->string('fetch_status', 30)->default('not_requested');
            $table->string('apply_status', 30)->default('pending');
            $table->unsignedInteger('checked')->default(0);
            $table->unsignedInteger('changed')->default(0);
            $table->json('skipped')->nullable();
            $table->json('skipped_details')->nullable();
            $table->string('error_code', 150)->nullable();
            $table->timestamps();
            $table->index(['reason','settings_version']);
        });
        Schema::table('product_cny_pricings', function (Blueprint $table) {
            $table->unsignedBigInteger('formula_version')->default(0);
        });
        Schema::table('cny_price_revisions', function (Blueprint $table) {
            $table->unsignedBigInteger('run_id')->nullable()->index();
            $table->string('site_sync_status', 24)->nullable()->index();
            $table->timestamp('site_synced_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cny_price_revisions', function (Blueprint $table) {
            $table->dropIndex(['run_id']); $table->dropIndex(['site_sync_status']);
            $table->dropColumn(['run_id','site_sync_status','site_synced_at']);
        });
        Schema::table('product_cny_pricings', fn (Blueprint $table) => $table->dropColumn('formula_version'));
        Schema::dropIfExists('cny_pricing_runs');
        Schema::dropIfExists('cny_pricing_settings');
    }
};
