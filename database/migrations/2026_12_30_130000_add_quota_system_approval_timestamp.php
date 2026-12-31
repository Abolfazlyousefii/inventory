<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouse_sales_limit_approvals', function (Blueprint $table) {
            $table->dateTime('system_approved_at')->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve the verification method of previously approved sales.');
    }
};
