<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dispatch_receipts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('invoice_id')->unique();
            $table->string('method_name');
            $table->string('method_type', 16);
            $table->unsignedBigInteger('freight');
            $table->unsignedBigInteger('charged');
            $table->string('recipient')->nullable();
            $table->string('mobile', 64)->nullable();
            $table->text('address')->nullable();
            $table->string('address_source', 16);
            $table->unsignedSmallInteger('packages');
            $table->string('tracking_code', 100)->nullable()->index();
            $table->unsignedBigInteger('operator_id');
            $table->string('operator_name');
            $table->timestamp('dispatched_at');
        });
        Schema::table('shipping_methods', function (Blueprint $table) {
            // Existing rows retain their original settings. The model recognises legacy Persian labels.
            $table->string('dispatch_type', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shipping_methods', fn (Blueprint $table) => $table->dropColumn('dispatch_type'));
        Schema::dropIfExists('dispatch_receipts');
    }
};
