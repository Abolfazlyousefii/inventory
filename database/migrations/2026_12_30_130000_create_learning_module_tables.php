<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('learning_categories', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('slug', 160)->unique();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['is_active', 'sort_order']);
        });

        Schema::create('learning_courses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('learning_category_id')->constrained('learning_categories')->cascadeOnDelete();
            $table->string('title', 160);
            $table->string('slug', 180)->unique();
            $table->text('description')->nullable();
            $table->boolean('is_published')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['learning_category_id', 'is_published', 'sort_order'], 'learning_courses_listing_idx');
        });

        Schema::create('learning_lessons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('learning_course_id')->constrained('learning_courses')->cascadeOnDelete();
            $table->string('title', 180);
            $table->string('slug', 200)->unique();
            $table->string('summary', 500)->nullable();
            $table->longText('description')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->boolean('is_published')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['learning_course_id', 'is_published', 'sort_order'], 'learning_lessons_listing_idx');
        });

        Schema::create('learning_media', function (Blueprint $table) {
            $table->id();
            $table->foreignId('learning_lesson_id')->constrained('learning_lessons')->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 20);
            $table->string('disk', 40)->default('learning');
            $table->string('path', 500)->unique();
            $table->string('original_name', 255);
            $table->string('mime_type', 150)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('status', 20)->default('ready');
            $table->boolean('is_primary')->default(false);
            $table->timestamp('upload_expires_at')->nullable();
            $table->timestamps();
            $table->index(['learning_lesson_id', 'kind', 'status', 'is_primary'], 'learning_media_lesson_kind_idx');
        });

        Schema::create('learning_progress', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('learning_lesson_id')->constrained('learning_lessons')->cascadeOnDelete();
            $table->unsignedInteger('last_position_seconds')->default(0);
            $table->unsignedInteger('max_position_seconds')->default(0);
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('last_watched_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'learning_lesson_id'], 'learning_progress_user_lesson_unique');
            $table->index(['user_id', 'completed_at', 'last_watched_at'], 'learning_progress_user_status_idx');
        });

        Schema::create('learning_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('learning_lesson_id')->constrained('learning_lessons')->cascadeOnDelete();
            $table->longText('content');
            $table->timestamps();
            $table->unique(['user_id', 'learning_lesson_id'], 'learning_notes_user_lesson_unique');
        });

        Schema::create('learning_ratings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('learning_lesson_id')->constrained('learning_lessons')->cascadeOnDelete();
            $table->unsignedTinyInteger('rating');
            $table->string('comment', 1000)->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'learning_lesson_id'], 'learning_ratings_user_lesson_unique');
        });

        Schema::create('learning_user_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->boolean('mini_player_enabled')->default(false);
            $table->boolean('pip_enabled')->default(false);
            $table->decimal('playback_rate', 3, 2)->default(1.00);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('learning_user_preferences');
        Schema::dropIfExists('learning_ratings');
        Schema::dropIfExists('learning_notes');
        Schema::dropIfExists('learning_progress');
        Schema::dropIfExists('learning_media');
        Schema::dropIfExists('learning_lessons');
        Schema::dropIfExists('learning_courses');
        Schema::dropIfExists('learning_categories');
    }
};
