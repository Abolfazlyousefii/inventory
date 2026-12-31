<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('learning_lesson_preferences', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('learning_lesson_id')->constrained('learning_lessons')->cascadeOnDelete();
            $table->boolean('mini_player_enabled')->default(false);
            $table->boolean('pip_enabled')->default(false);
            $table->timestamps();
            $table->unique(['user_id', 'learning_lesson_id'], 'learning_lesson_preferences_user_lesson_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('learning_lesson_preferences');
    }
};
