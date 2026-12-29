<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouse_sales_limit_approvals', function (Blueprint $table) {
            $table->unsignedBigInteger('executive_id')->nullable();
            $table->unsignedBigInteger('forwarded_by')->nullable();
            $table->dateTime('forwarded_at')->nullable();
            $table->text('forward_note')->nullable();
            $table->char('submit_version', 64)->nullable();
            $table->dateTime('auto_submitted_at')->nullable();
            $table->index(['executive_id', 'status', 'expires_at'], 'quota_executive_queue');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Keep referral history when rolling back application code.');
    }
};
