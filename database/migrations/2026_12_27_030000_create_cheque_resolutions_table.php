<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cheque_resolutions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cheque_id')->constrained('cheques')->restrictOnDelete();
            $table->foreignId('replacement_id')->nullable()->unique()->constrained('cheques')->restrictOnDelete();
            $table->string('kind', 16);
            $table->date('effective_date');
            $table->string('cash_reference', 100)->nullable();
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('created_by');
            $table->unsignedInteger('revision');
            $table->timestamp('created_at');
            $table->unique(['cheque_id', 'revision']);
        });
    }

    public function down(): void
    {
        if (DB::table('cheque_resolutions')->exists()) {
            throw new RuntimeException('سوابق تعیین تکلیف چک وجود دارد و حذف نمی‌شود.');
        }
        Schema::dropIfExists('cheque_resolutions');
    }
};
