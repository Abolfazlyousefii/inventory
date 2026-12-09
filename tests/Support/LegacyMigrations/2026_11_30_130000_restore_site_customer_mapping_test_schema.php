<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->guardTestDatabase();

        // The production customer mapping already exists; restore it only in
        // the historical SQLite fixture used by the external order tests.
        if (! Schema::hasColumn('customers', 'site_customer_id')) {
            Schema::table('customers', function (Blueprint $table): void {
                $table->unsignedBigInteger('site_customer_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        $this->guardTestDatabase();

        if (Schema::hasColumn('customers', 'site_customer_id')) {
            Schema::table('customers', function (Blueprint $table): void {
                $table->dropIndex(['site_customer_id']);
                $table->dropColumn('site_customer_id');
            });
        }
    }

    private function guardTestDatabase(): void
    {
        if (! app()->environment('testing')
            || DB::connection()->getDriverName() !== 'sqlite'
            || DB::connection()->getDatabaseName() !== ':memory:') {
            throw new RuntimeException('Site customer mapping fixture requires the isolated in-memory SQLite test database.');
        }
    }
};
