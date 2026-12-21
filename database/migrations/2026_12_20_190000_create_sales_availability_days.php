<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_availability_days', function (Blueprint $table) {
            $table->unsignedBigInteger('warehouse_id');
            $table->date('day');
            $table->char('samples', 96);
            // A compact union of positive observations. Historical IDs must survive catalogue changes.
            $table->longText('skus');
            $table->primary(['warehouse_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_availability_days');
    }
};
