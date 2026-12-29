<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_call_referrals', function (Blueprint $table) {
            $table->id();
            // The original survey/call and its personal callback remain independent records.
            $table->unsignedBigInteger('call_id')->nullable();
            $table->string('kind', 12);
            $table->unique(['call_id', 'kind']);
            $table->uuid('request_key')->nullable()->unique(); // standalone leads only
            $table->unsignedBigInteger('operator_id');
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->string('contact_name');
            $table->string('contact_phone', 32)->nullable();
            $table->text('summary');
            $table->unsignedBigInteger('manager_id')->nullable();
            $table->unsignedBigInteger('assignee_id');
            $table->string('status', 12);
            $table->date('due_date');
            $table->timestamp('assigned_at')->nullable();
            $table->text('result')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['assignee_id', 'status', 'due_date'], 'call_referral_inbox');
            $table->index(['manager_id', 'status', 'id'], 'call_referral_leads');
            $table->index(['operator_id', 'created_at'], 'call_referral_outbox');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_call_referrals');
    }
};
