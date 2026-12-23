<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')
            ->whereIn('key', [
                'customers.view',
                'customers.create',
                'customers.edit',
                'customers.status.manage',
                'customers.delete',
                'customers.import',
                'customers.export',
            ])
            ->update(['group' => 'اشخاص و طرف‌حساب‌ها']);

        DB::table('permissions')->where('key', 'customers.view')->update([
            'name' => 'مشاهده اشخاص و طرف‌حساب‌ها',
        ]);
        DB::table('permissions')->where('key', 'customers.create')->update([
            'name' => 'ثبت مشتری',
        ]);
        DB::table('permissions')->where('key', 'customers.edit')->update([
            'name' => 'ویرایش اطلاعات مشتری',
        ]);
    }

    public function down(): void
    {
        DB::table('permissions')
            ->whereIn('key', [
                'customers.view',
                'customers.create',
                'customers.edit',
                'customers.status.manage',
                'customers.delete',
                'customers.import',
                'customers.export',
            ])
            ->update(['group' => 'مشتریان']);

        DB::table('permissions')->where('key', 'customers.view')->update([
            'name' => 'مشاهده مشتریان',
        ]);
        DB::table('permissions')->where('key', 'customers.create')->update([
            'name' => 'ایجاد مشتری',
        ]);
        DB::table('permissions')->where('key', 'customers.edit')->update([
            'name' => 'ویرایش مشتری',
        ]);
    }
};
