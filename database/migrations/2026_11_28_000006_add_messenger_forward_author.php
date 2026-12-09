<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('messenger_messages', 'forwarded_from_name')) {
            Schema::table('messenger_messages', fn (Blueprint $table) => $table->string('forwarded_from_name', 255)->nullable());
        }
    }

    public function down(): void
    {
        if (DB::table('messenger_messages')->whereNotNull('forwarded_from_name')->exists()) {
            throw new RuntimeException('Rolling back would discard forwarded message attribution.');
        }
        Schema::table('messenger_messages', fn (Blueprint $table) => $table->dropColumn('forwarded_from_name'));
    }
};
