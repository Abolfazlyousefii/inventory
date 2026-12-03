<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_survey_calls', function (Blueprint $t) {
            $t->id();
            $t->uuid('request_key')->unique();
            $t->char('request_hash', 64);
            $t->unsignedBigInteger('operator_id');
            $t->unsignedBigInteger('customer_id');
            $t->unsignedBigInteger('satisfaction_id')->nullable()->unique();
            $t->unsignedBigInteger('followup_id')->nullable();
            $t->string('result', 20);
            $t->text('note')->nullable();
            $t->timestamps();
            $t->index(['operator_id', 'created_at']);
            $t->index(['customer_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_survey_calls');
    }
};
