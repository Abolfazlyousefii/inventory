<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personnel_payment_views', function (Blueprint $table) {
            $table->foreignId('personnel_entry_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->timestamp('viewed_at');
            $table->primary(['user_id', 'personnel_entry_id', 'version'], 'payment_views_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personnel_payment_views');
    }
};
