<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('messenger_groups', 'allow_forward')) Schema::table('messenger_groups', fn (Blueprint $table) => $table->boolean('allow_forward')->default(true));
        if (!Schema::hasColumn('messenger_groups', 'members_can_pin')) Schema::table('messenger_groups', fn (Blueprint $table) => $table->boolean('members_can_pin')->default(false));
        if (!Schema::hasColumn('messenger_messages', 'forwarded')) Schema::table('messenger_messages', fn (Blueprint $table) => $table->boolean('forwarded')->default(false));
        if (!Schema::hasTable('messenger_pins')) {
            Schema::create('messenger_pins', function (Blueprint $table) {
                $table->string('conversation_key', 64)->primary();
                $table->foreignId('message_id')->constrained('messenger_messages')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (DB::table('messenger_pins')->exists() || DB::table('messenger_messages')->where('forwarded', true)->exists() || DB::table('messenger_groups')->where('allow_forward', false)->orWhere('members_can_pin', true)->exists()) {
            throw new RuntimeException('Rolling back would discard messenger pins or forwarding settings.');
        }
        Schema::dropIfExists('messenger_pins');
        Schema::table('messenger_messages', fn (Blueprint $table) => $table->dropColumn('forwarded'));
        Schema::table('messenger_groups', fn (Blueprint $table) => $table->dropColumn(['allow_forward', 'members_can_pin']));
    }
};
