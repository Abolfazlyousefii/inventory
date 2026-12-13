<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seller_business_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->uuid('public_key')->unique();
            $table->string('work_phone', 11)->nullable();
            $table->boolean('is_published')->default(false);
            $table->timestamps();
        });

        Schema::create('seller_business_card_leads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seller_business_card_id')->constrained()->cascadeOnDelete();
            $table->string('name', 70);
            $table->string('mobile', 11);
            $table->string('shop', 70)->nullable();
            $table->string('city', 40)->nullable();
            $table->string('topic', 20);
            $table->string('status', 20)->default('new');
            $table->string('note', 350)->nullable();
            $table->dateTime('due_at')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->unique(['seller_business_card_id', 'mobile'], 'seller_card_lead_mobile_unique');
            $table->index(['seller_business_card_id', 'status', 'created_at'], 'seller_card_lead_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seller_business_card_leads');
        Schema::dropIfExists('seller_business_cards');
    }
};
