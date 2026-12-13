<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Existing deployments may already have the retired OTP table.
        // Preserve its rows and do not replace or silently alter its schema.
        if (Schema::hasTable('user_login_codes')) {
            if (! Schema::hasColumns('user_login_codes', [
                'id', 'user_id', 'phone', 'code_hash', 'attempts',
                'expires_at', 'consumed_at', 'created_at', 'updated_at',
            ])) {
                throw new RuntimeException('Existing ERP OTP storage schema needs review; no data was changed.');
            }

            return;
        }

        Schema::create('user_login_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('phone', 20);
            $table->string('code_hash');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
            $table->index(['phone', 'consumed_at']);
            $table->index(['user_id', 'consumed_at']);
        });
    }

    public function down(): void
    {
        // This is a compatibility repair, not a feature-owned table.
        // A rollback must not drop an existing authentication table or its records.
    }
};
