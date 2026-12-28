<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_call_plan_entries', function (Blueprint $table) {
            $table->id();
            $table->date('plan_date');
            $table->unsignedBigInteger('operator_id');
            $table->unsignedBigInteger('customer_id');
            $table->char('phone_key', 64);
            $table->unsignedSmallInteger('position');
            $table->string('segment', 20);
            $table->string('reason');
            $table->boolean('carried')->default(false);
            $table->unsignedInteger('purchases')->nullable();
            $table->date('last_date')->nullable();
            $table->text('product')->nullable();
            $table->unsignedBigInteger('followup_id')->nullable();
            $table->unsignedBigInteger('call_id')->nullable()->unique();
            $table->timestamps();

            $table->unique(['plan_date', 'phone_key'], 'contact_day_phone');
            $table->unique(['plan_date', 'customer_id'], 'contact_day_customer');
            $table->unique(['operator_id', 'plan_date', 'position'], 'contact_day_position');
            $table->index(['operator_id', 'plan_date', 'call_id'], 'contact_day_queue');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_call_plan_entries');
    }
};
