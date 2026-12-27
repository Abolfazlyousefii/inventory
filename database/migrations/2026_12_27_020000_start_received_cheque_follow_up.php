<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A single, environment-local boundary. Do not update the existing
        // cheques or infer their bank status from dates, payments or deposits.
        Schema::create('cheque_tracking_start', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('last_cheque_id');
            $table->unsignedBigInteger('last_payment_id');
            $table->timestamp('started_at');
        });
        DB::table('cheque_tracking_start')->insert([
            'id' => 1,
            'last_cheque_id' => DB::table('cheques')->max('id') ?? 0,
            'last_payment_id' => DB::table('invoice_payments')->max('id') ?? 0,
            'started_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('cheque_tracking_start');
    }
};
