<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('profile_national_code')->nullable();
            $table->date('profile_birth_date')->nullable();
            $table->string('profile_city', 60)->nullable();
        });

        Schema::table('seller_business_card_leads', function (Blueprint $table) {
            $table->uuid('request_key')->nullable();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->unique(['seller_business_card_id', 'request_key'], 'seller_card_lead_request_unique');
        });

        Schema::table('seller_business_card_leads', function (Blueprint $table) {
            $table->dropUnique('seller_card_lead_mobile_unique');
        });
    }

    public function down(): void
    {
        Schema::table('seller_business_card_leads', function (Blueprint $table) {
            $table->unique(['seller_business_card_id', 'mobile'], 'seller_card_lead_mobile_unique');
            $table->dropUnique('seller_card_lead_request_unique');
            $table->dropConstrainedForeignId('customer_id');
            $table->dropColumn('request_key');
        });

        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['profile_national_code', 'profile_birth_date', 'profile_city']));
    }
};
