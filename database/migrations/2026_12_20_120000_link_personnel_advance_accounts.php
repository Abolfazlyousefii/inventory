<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('personnel_account_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->restrictOnDelete();
            $table->foreignId('customer_id')->unique()->constrained('customers')->restrictOnDelete();
            $table->foreignId('linked_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });

        // Existing personnel documents and earlier payouts have no automatic association.
        Schema::table('personnel_account_documents', function (Blueprint $table) {
            $table->foreignId('personnel_entry_id')->nullable()->unique()
                ->constrained('personnel_entries')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        if (DB::table('personnel_account_links')->exists()
            || DB::table('personnel_account_documents')->whereNotNull('personnel_entry_id')->exists()) {
            throw new RuntimeException('برای حفظ ارتباط پرسنل و اسناد ثبت‌شده، بازگشت این تغییر نیاز به بررسی مالی دارد.');
        }

        Schema::table('personnel_account_documents', function (Blueprint $table) {
            $table->dropForeign(['personnel_entry_id']);
            $table->dropUnique(['personnel_entry_id']);
            $table->dropColumn('personnel_entry_id');
        });
        Schema::dropIfExists('personnel_account_links');
    }
};
