<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouse_sales_limit_approvals', function (Blueprint $table) {
            $table->text('emergency_reason')->nullable();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Preserve the reasons for emergency quota decisions.');
    }
};
