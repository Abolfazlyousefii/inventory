<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Empty by design. Historical IDs are database-specific and can be
        // entirely legitimate on another installation.
        Schema::create('legacy_sale_archives', function (Blueprint $table) {
            $table->unsignedBigInteger('ledger_id')->primary();
            $table->uuid('batch_id')->index();
            $table->string('invoice_number');
            $table->date('statement_date');
            $table->json('original_ledger');
            $table->unsignedBigInteger('cheque_id')->nullable()->unique();
            $table->json('original_cheque')->nullable();
            $table->string('reason');
            $table->timestamp('archived_at');
        });
    }

    public function down(): void
    {
        if (DB::table('legacy_sale_archives')->exists()) {
            throw new RuntimeException('بایگانی اسناد فروش خالی نیست. حذف سوابق مالی مجاز نیست.');
        }

        Schema::dropIfExists('legacy_sale_archives');
    }
};
