<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('learning_media', function (Blueprint $table): void {
            $table->unsignedInteger('multipart_part_size_bytes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('learning_media', function (Blueprint $table): void {
            $table->dropColumn('multipart_part_size_bytes');
        });
    }
};
