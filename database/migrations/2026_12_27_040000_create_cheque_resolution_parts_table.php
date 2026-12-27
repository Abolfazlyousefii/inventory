<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cheque_resolution_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('resolution_id')->constrained('cheque_resolutions')->restrictOnDelete();
            $table->foreignId('invoice_payment_id')->constrained('invoice_payments')->restrictOnDelete();
            // A cash part is evidence on the original receipt, never another payment or cheque.
            $table->foreignId('cheque_id')->nullable()->unique()->constrained('cheques')->restrictOnDelete();
            $table->unsignedBigInteger('offset_rial');
            $table->unsignedBigInteger('amount');
            $table->unique(['resolution_id','offset_rial']);
            $table->index(['invoice_payment_id', 'offset_rial']);
        });
    }

    public function down(): void
    {
        if (DB::table('cheque_resolution_parts')->exists()) {
            throw new RuntimeException('سابقهٔ تسویه ترکیبی یا چندچکی وجود دارد و حذف نمی‌شود.');
        }
        Schema::dropIfExists('cheque_resolution_parts');
    }
};
