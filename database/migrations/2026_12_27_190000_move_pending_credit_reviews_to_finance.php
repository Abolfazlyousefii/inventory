<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('preinvoice_orders', 'sales_stage')) {
            return;
        }

        // Route existing requests without recording an approval or restarting the reservation.
        DB::table('preinvoice_orders')
            ->where('status', 'pending_finance')
            ->where('sales_stage', 'credit')
            ->update(['sales_stage' => 'finance']);
    }

    public function down(): void
    {
        // A finance user may already have processed the request. Never reopen completed decisions.
    }
};
