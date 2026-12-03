<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_satisfactions', fn (Blueprint $t) => $t->unsignedBigInteger('followup_id')->nullable()->index());
    }

    public function down(): void
    {
        Schema::table('customer_satisfactions', fn (Blueprint $t) => $t->dropColumn('followup_id'));
    }
};
