<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Add a replacement index first: MySQL may use the old unique index for a foreign key.
        if (! Schema::hasIndex('learning_notes', 'learning_notes_user_lesson_idx')) {
            Schema::table('learning_notes', function (Blueprint $table): void {
                $table->index(['user_id', 'learning_lesson_id'], 'learning_notes_user_lesson_idx');
            });
        }
        if (Schema::hasIndex('learning_notes', 'learning_notes_user_lesson_unique')) {
            Schema::table('learning_notes', function (Blueprint $table): void {
                $table->dropUnique('learning_notes_user_lesson_unique');
            });
        }
        if (! Schema::hasColumn('learning_lesson_preferences', 'playback_rate')) {
            Schema::table('learning_lesson_preferences', function (Blueprint $table): void {
                $table->decimal('playback_rate', 3, 2)->default(1);
            });
        }
    }

    public function down(): void
    {
        // Never silently discard notes to satisfy the old unique constraint.
        if (DB::table('learning_notes')->select('user_id', 'learning_lesson_id')
            ->groupBy('user_id', 'learning_lesson_id')->havingRaw('COUNT(*) > 1')->first()) {
            throw new \RuntimeException('Multiple learning notes exist. Export them before restoring the single-note schema.');
        }
        Schema::table('learning_notes', function (Blueprint $table): void {
            $table->unique(['user_id', 'learning_lesson_id'], 'learning_notes_user_lesson_unique');
        });
        Schema::table('learning_notes', function (Blueprint $table): void {
            $table->dropIndex('learning_notes_user_lesson_idx');
        });
        Schema::table('learning_lesson_preferences', function (Blueprint $table): void {
            $table->dropColumn('playback_rate');
        });
    }
};
