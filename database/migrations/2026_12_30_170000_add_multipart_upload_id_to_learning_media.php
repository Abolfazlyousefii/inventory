<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('learning_media', function (Blueprint $table): void {
            $table->string('multipart_upload_id', 1024)->nullable()->after('upload_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('learning_media', function (Blueprint $table): void {
            $table->dropColumn('multipart_upload_id');
        });
    }
};
