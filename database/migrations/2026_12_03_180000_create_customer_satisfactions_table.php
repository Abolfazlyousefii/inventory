<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_satisfactions', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('legacy_id')->nullable()->unique();
            $t->uuid('request_key')->nullable()->unique();
            $t->unsignedBigInteger('customer_id')->nullable()->index();
            $t->unsignedBigInteger('created_by')->nullable()->index();
            $t->string('customer_name');
            $t->string('customer_phone', 40)->nullable();
            $t->string('creator_name')->nullable();
            $t->string('seller_name')->nullable();
            $t->date('submitted_at')->index();
            $t->string('purchase_status', 30)->nullable()->index();
            $t->json('answers');
            $t->json('legacy_payload')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_satisfactions');
    }
};
