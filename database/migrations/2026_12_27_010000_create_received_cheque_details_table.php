<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('received_cheque_details', function (Blueprint $table) {
            $table->foreignId('cheque_id')->primary()->constrained('cheques')->cascadeOnDelete();
            $table->string('sayad_id', 16)->nullable()->unique();
            $table->string('image_path')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        if (DB::table('received_cheque_details')->exists()) {
            throw new RuntimeException('مشخصات تکمیلی چک‌ها را قبل از حذف بررسی کنید.');
        }
        Schema::dropIfExists('received_cheque_details');
    }
};
