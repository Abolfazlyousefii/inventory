<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('learning_categories', function (Blueprint $table): void {
            $table->string('sidebar_key', 32)->nullable()->unique()->after('slug');
        });

        // Keep legacy categories and their courses intact, but remove them from
        // the employee-facing catalogue until an administrator reassigns them.
        DB::table('learning_categories')->whereNull('sidebar_key')->update(['is_active' => false]);

        $sections = [
            'products' => 'کالاهای آریا',
            'warehouse' => config('app.warehouse_section_name', 'انبارداری شرکت آریا'),
            'sales' => 'بازرگانی و فروش',
            'finance' => 'مالی',
            'personnel' => 'پرسنل و همکاری',
            'config' => 'پیکربندی',
        ];

        foreach ($sections as $sortOrder => $label) {
            // Reuse a matching old record when one exists, so courses already
            // assigned to an exact sidebar section keep their relationship.
            $existing = DB::table('learning_categories')
                ->whereNull('sidebar_key')
                ->where('name', $label)
                ->orderBy('id')
                ->first();

            if ($existing) {
                DB::table('learning_categories')->where('id', $existing->id)->update([
                    'sidebar_key' => $sortOrder,
                    'is_active' => true,
                    'sort_order' => array_search($sortOrder, array_keys($sections), true),
                    'updated_at' => now(),
                ]);

                continue;
            }

            $slug = 'learning-sidebar-'.$sortOrder;
            while (DB::table('learning_categories')->where('slug', $slug)->exists()) {
                $slug .= '-section';
            }

            DB::table('learning_categories')->insert([
                'name' => $label,
                'slug' => $slug,
                'sidebar_key' => $sortOrder,
                'description' => 'آموزش‌ها و راهنماهای مرتبط با بخش '.$label,
                'is_active' => true,
                'sort_order' => array_search($sortOrder, array_keys($sections), true),
                'created_by' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('learning_categories', function (Blueprint $table): void {
            $table->dropUnique('learning_categories_sidebar_key_unique');
            $table->dropColumn('sidebar_key');
        });
    }
};
