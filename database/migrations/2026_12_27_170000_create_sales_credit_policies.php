<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_credit_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->unique();
            $table->unsignedBigInteger('limit_rial');
            $table->boolean('include_pending_cheques')->default(false);
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('changed_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('sales_credit_policies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->unique()->constrained('customers')->restrictOnDelete();
            $table->foreignId('group_id')->nullable()->index()->constrained('sales_credit_groups')->restrictOnDelete();
            $table->unsignedBigInteger('limit_rial')->nullable();
            $table->boolean('include_pending_cheques')->default(false);
            $table->decimal('rate', 7, 4)->default(0);
            $table->unsignedTinyInteger('months')->default(0);
            $table->string('fee_mode', 16)->default('simple');
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('changed_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('sales_credit_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('group_id')->nullable()->constrained('sales_credit_groups')->restrictOnDelete();
            $table->foreignId('changed_by')->constrained('users')->restrictOnDelete();
            $table->json('before');
            $table->json('after');
            $table->timestamp('created_at');
            $table->index(['customer_id', 'id']);
            $table->index(['group_id', 'id']);
        });
    }

    public function down(): void
    {
        $tables = ['sales_credit_changes', 'sales_credit_policies', 'sales_credit_groups'];
        foreach ($tables as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('برای حفظ سوابق اعتبار مشتریان، بازگشت این تغییر به بررسی نیاز دارد.');
            }
        }
        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }
    }
};
