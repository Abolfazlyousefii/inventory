<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('customer_interactions', function (Blueprint $t) {
            $t->dateTime('activity_at')->nullable();
            $t->string('outcome', 24)->nullable();
            $t->text('next_action')->nullable();
            $t->string('sales_document_type', 16)->nullable();
            $t->unsignedBigInteger('sales_document_id')->nullable();
            $t->unsignedInteger('report_version')->default(1);
            $t->dateTime('revision_recorded_at')->nullable();
            // NULL is intentionally legacy, not approved or pending.
            $t->string('review_status', 20)->nullable();
            $t->foreignId('reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $t->dateTime('reviewed_at')->nullable();
            $t->text('review_reason')->nullable();
            $t->index(['author_id','activity_at'], 'ci_sales_activity_idx');
            $t->index(['author_id','created_at'], 'ci_sales_legacy_idx');
            $t->index(['author_id','review_status','revision_recorded_at'], 'ci_sales_review_idx');
        });
        Schema::create('customer_interaction_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('interaction_id')->constrained('customer_interactions')->restrictOnDelete();
            $t->unsignedInteger('version');
            $t->json('snapshot');
            $t->timestamps();
            $t->unique(['interaction_id','version']);
        });
        Schema::table('customer_followups', function (Blueprint $t) {
            // A scheduled task is not a completed communication. Keep the existing FK;
            // only allow a task to exist before the first communication.
            $t->unsignedBigInteger('interaction_id')->nullable()->change();
            $t->string('kind',20)->nullable();
            $t->string('priority',12)->default('normal');
            $t->uuid('schedule_request_key')->nullable()->unique();
            $t->string('schedule_request_hash',64)->nullable();
            $t->foreignId('completion_interaction_id')->nullable()->constrained('customer_interactions')->restrictOnDelete();
            $t->index(['assigned_to','due_at'], 'cf_sales_calendar_idx');
        });
    }

    public function down(): void
    {
        // Do not silently drop revision history or orphan genuine calendar tasks.
        throw new RuntimeException('Sales activity data must be backed up and migrated explicitly before rolling back this migration.');
    }
};
