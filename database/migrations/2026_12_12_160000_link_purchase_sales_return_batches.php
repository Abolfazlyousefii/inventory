<?php

use App\Models\ActivityLog;
use App\Models\Customer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sales_return_documents', 'purchase_batch_id')) {
            Schema::table('sales_return_documents', function (Blueprint $table) {
                $table->unsignedBigInteger('purchase_batch_id')->nullable()->index();
            });
        }

        ActivityLog::query()->where('subject_type', Customer::class)
            ->where('action', 'sales_return.purchase_batch')
            ->chunkById(250, function ($logs) {
                foreach ($logs as $log) {
                    $ids = collect($log->properties['documents'] ?? [])->pluck('id')
                        ->map(fn ($id) => (int) $id)->filter()->unique()->values();
                    if ($ids->count() < 2) {
                        continue;
                    }

                    // The audit entry identifies a single submission even if a draft was later deleted.
                    DB::table('sales_return_documents')->where('customer_id', $log->subject_id)
                        ->where('source_type', 'internal_invoice')->whereIn('id', $ids)
                        ->whereNull('purchase_batch_id')->update(['purchase_batch_id' => $ids->first()]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('sales_return_documents', function (Blueprint $table) {
            $table->dropIndex(['purchase_batch_id']);
            $table->dropColumn('purchase_batch_id');
        });
    }
};
