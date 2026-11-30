<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // Nullable fields leave existing groups intact; safe to resume an interrupted migration.
        foreach (['image_key', 'image_mime', 'image_size'] as $column) {
            if (Schema::hasColumn('messenger_groups', $column)) continue;
            Schema::table('messenger_groups', function (Blueprint $table) use ($column) {
                if ($column === 'image_size') $table->unsignedInteger($column)->nullable();
                else $table->string($column, $column === 'image_mime' ? 64 : 255)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('messenger_groups', 'image_key') && DB::table('messenger_groups')->whereNotNull('image_key')->exists()) {
            throw new RuntimeException('Remove group photos before rolling back this migration.');
        }
        foreach (['image_key', 'image_mime', 'image_size'] as $column) {
            if (Schema::hasColumn('messenger_groups', $column)) Schema::table('messenger_groups', fn (Blueprint $table) => $table->dropColumn($column));
        }
    }
};
