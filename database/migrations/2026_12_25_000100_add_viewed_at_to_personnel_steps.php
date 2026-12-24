<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('personnel_steps', function (Blueprint $table) {
            $table->timestamp('viewed_at')->nullable();
            $table->index(['approver_id', 'status', 'viewed_at'], 'personnel_steps_unseen_leave_idx');
        });
    }

    public function down(): void
    {
        Schema::table('personnel_steps', function (Blueprint $table) {
            $table->dropIndex('personnel_steps_unseen_leave_idx');
            $table->dropColumn('viewed_at');
        });
    }
};
