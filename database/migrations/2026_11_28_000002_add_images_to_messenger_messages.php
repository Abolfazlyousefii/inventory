<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('messenger_messages', function (Blueprint $table) {
            $table->string('image_key')->nullable();
            $table->string('image_mime', 32)->nullable();
            $table->unsignedInteger('image_size')->nullable();
            $table->unsignedSmallInteger('image_width')->nullable();
            $table->unsignedSmallInteger('image_height')->nullable();
            $table->string('image_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('messenger_messages', function (Blueprint $table) {
            $table->dropColumn(['image_key', 'image_mime', 'image_size', 'image_width', 'image_height', 'image_hash']);
        });
    }
};
