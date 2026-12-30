<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouse_sales_limit_approvals', function (Blueprint $table) {
            // Stamped only on a delegated decision. Existing assignments and challenges stay intact.
            $table->unsignedBigInteger('manager_delegate_id')->nullable();
            $table->json('delegate_otp')->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve delegated decisions and referral history on rollback.');
    }
};
