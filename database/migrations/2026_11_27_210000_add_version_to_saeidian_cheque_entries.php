<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void { Schema::table('saeidian_cheque_entries', fn(Blueprint $table) => $table->unsignedInteger('version')->default(1)); }
    public function down(): void { Schema::table('saeidian_cheque_entries', fn(Blueprint $table) => $table->dropColumn('version')); }
};
