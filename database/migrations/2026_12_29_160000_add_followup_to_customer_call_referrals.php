<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_call_referrals', function (Blueprint $table) {
            $table->string('referral_category', 24)->nullable();
            $table->timestamp('rescheduled_at')->nullable();
            $table->string('demo_key', 64)->nullable()->unique();
        });
        Schema::create('customer_call_referral_followups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('referral_id')->constrained('customer_call_referrals')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->text('note');
            $table->date('due_date');
            $table->timestamp('created_at');
            $table->index(['referral_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_call_referral_followups');
        Schema::table('customer_call_referrals', function (Blueprint $table) {
            $table->dropUnique(['demo_key']);
            $table->dropColumn(['referral_category', 'rescheduled_at', 'demo_key']);
        });
    }
};
