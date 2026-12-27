<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('warehouse_sales_limit_approvals', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->uuid('request_key');
            $table->unsignedBigInteger('preinvoice_order_id');
            $table->string('preinvoice_uuid', 64);
            $table->unsignedBigInteger('rule_id');
            $table->unsignedInteger('rule_version');
            $table->unsignedInteger('version')->default(1);
            $table->unsignedBigInteger('period_id');
            $table->unsignedBigInteger('requester_id');
            $table->unsignedBigInteger('approver_id');
            $table->unsignedBigInteger('customer_id');
            $table->unsignedBigInteger('seller_id')->nullable();
            $table->string('status', 20)->default('pending');
            $table->text('reason');
            $table->char('fingerprint', 64);
            $table->string('document_version', 64)->nullable();
            $table->json('items_snapshot');
            $table->json('document_snapshot')->nullable();
            $table->json('approved_items_snapshot')->nullable();
            $table->dateTime('requested_at');
            $table->dateTime('expires_at');
            $table->dateTime('decided_at')->nullable();
            $table->text('decision_reason')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->dateTime('approval_expires_at')->nullable();
            $table->dateTime('consumed_at')->nullable();
            $table->uuid('otp_challenge_id')->nullable();
            $table->char('otp_hash', 64)->nullable();
            $table->char('otp_session_hash', 64)->nullable();
            $table->char('otp_recipient_hash', 64)->nullable();
            $table->dateTime('otp_expires_at')->nullable();
            $table->dateTime('otp_sent_at')->nullable();
            $table->dateTime('otp_verified_at')->nullable();
            $table->string('otp_delivery_status', 20)->nullable();
            $table->unsignedTinyInteger('otp_attempts')->default(0);
            $table->unsignedTinyInteger('otp_send_count')->default(0);
            $table->dateTime('otp_last_sent_at')->nullable();
            $table->timestamps();

            $table->unique(['requester_id', 'request_key'], 'sales_quota_approval_request_key');
            $table->index(['approver_id', 'status', 'expires_at'], 'sales_quota_approval_inbox');
            $table->index(['preinvoice_order_id', 'status'], 'sales_quota_approval_order');
            $table->index(['customer_id', 'period_id', 'status'], 'sales_quota_approval_usage');
        });

        Schema::create('warehouse_sales_quota_outbox', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('approval_id');
            $table->string('status', 20)->default('pending');
            $table->unsignedBigInteger('recipient_user_id');
            $table->string('event_type', 24);
            $table->char('dedupe_key', 64)->unique();
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('available_at');
            $table->uuid('claimed_by')->nullable();
            $table->dateTime('locked_until')->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->timestamps();
            $table->index(['status', 'available_at', 'locked_until'], 'sales_quota_outbox_dispatch');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Sales quota approvals are an audit record. Preserve the tables and use the documented operational rollback procedure.');
    }
};
