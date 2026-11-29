<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('messenger_hidden_messages')) {
            if (!Schema::hasColumns('messenger_hidden_messages', ['message_id', 'user_id'])) {
                throw new RuntimeException('Existing messenger_hidden_messages has an unexpected schema.');
            }
        } else {
        Schema::create('messenger_hidden_messages', function (Blueprint $table) {
            $table->foreignId('message_id')->constrained('messenger_messages')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->primary(['message_id', 'user_id']);
            $table->index(['user_id', 'message_id']);
        });
        }
        if (!Schema::hasColumn('messenger_messages', 'reply_to_id')) {
            Schema::table('messenger_messages', function (Blueprint $table) {
                $table->unsignedBigInteger('reply_to_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('messenger_hidden_messages') && DB::table('messenger_hidden_messages')->exists()) {
            throw new RuntimeException('Rolling back would restore messages hidden by users.');
        }
        if (Schema::hasColumn('messenger_messages', 'reply_to_id')) {
            if (DB::table('messenger_messages')->whereNotNull('reply_to_id')->exists()) throw new RuntimeException('Rolling back would discard reply links.');
            Schema::table('messenger_messages', function (Blueprint $table) {
                $table->dropIndex(['reply_to_id']);
                $table->dropColumn('reply_to_id');
            });
        }
        Schema::dropIfExists('messenger_hidden_messages');
    }
};
