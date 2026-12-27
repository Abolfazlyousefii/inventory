<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        $approvalTable = 'warehouse_sales_limit_approvals';
        if (Schema::hasTable($approvalTable)) {
            $addPreinvoiceUuid = ! Schema::hasColumn($approvalTable, 'preinvoice_uuid');
            $addVersion = ! Schema::hasColumn($approvalTable, 'version');
            $addDocumentSnapshot = ! Schema::hasColumn($approvalTable, 'document_snapshot');
            $addOtpVerifiedAt = ! Schema::hasColumn($approvalTable, 'otp_verified_at');

            if ($addPreinvoiceUuid || $addVersion || $addDocumentSnapshot || $addOtpVerifiedAt) {
                Schema::table($approvalTable, function (Blueprint $table) use ($addPreinvoiceUuid, $addVersion, $addDocumentSnapshot, $addOtpVerifiedAt) {
                    if ($addPreinvoiceUuid) $table->string('preinvoice_uuid', 64)->nullable()->after('preinvoice_order_id');
                    if ($addVersion) $table->unsignedInteger('version')->default(1)->after('rule_version');
                    if ($addDocumentSnapshot) $table->json('document_snapshot')->nullable()->after('items_snapshot');
                    if ($addOtpVerifiedAt) $table->dateTime('otp_verified_at')->nullable()->after('otp_sent_at');
                });
            }
        }

        $outboxTable = 'warehouse_sales_quota_outbox';
        if (Schema::hasTable($outboxTable) && ! Schema::hasColumn($outboxTable, 'status')) {
            Schema::table($outboxTable, function (Blueprint $table) {
                $table->string('status', 20)->default('pending')->after('approval_id');
                $table->index(['status', 'available_at', 'locked_until'], 'sales_quota_outbox_status_dispatch');
            });
        }
    }

    public function down(): void
    {
        // Approval and delivery history is retained; never drop it during a routine rollback.
    }
};
