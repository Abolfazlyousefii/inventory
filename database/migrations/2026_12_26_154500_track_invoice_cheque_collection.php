<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cheques', function (Blueprint $table) {
            // Historical Sayad registration and due dates do not prove collection.
            $table->string('collection_state', 20)->nullable();
            $table->date('collection_date')->nullable();
            $table->unsignedInteger('collection_revision')->default(0);
        });
    }

    public function down(): void
    {
        if (DB::table('cheques')->whereNotNull('collection_state')->exists()) {
            throw new RuntimeException('سابقهٔ وضعیت چک‌ها وجود دارد. امکان حذف اطلاعات وصول نیست.');
        }

        Schema::table('cheques', function (Blueprint $table) {
            $table->dropColumn(['collection_state', 'collection_date', 'collection_revision']);
        });
    }
};
