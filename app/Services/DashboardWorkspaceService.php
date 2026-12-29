<?php

namespace App\Services;

use App\Models\PreinvoiceOrder;
use App\Models\User;
use App\Services\Correspondence\Eligibility;
use App\Support\PageAccessCatalog;
use App\Support\SalesWorkflow;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\DB;

class DashboardWorkspaceService
{
    /** A catalog contains only destinations the current user can actually open. */
    public function catalog(User $user): array
    {
        $cards = $this->cards($user);
        $extra = [
            ['finance.operations.index', 'عملیات مالی', 'مالی', 'document'],
            ['finance.reports.payment-calculator.index', 'ماشین‌حساب فروش شرایطی', 'مالی', 'calculator'],
            ['warehouse.sales-limits.index', 'سهمیه و حدود فروش', 'انبارداری', 'settings'],
        ];
        foreach ($extra as [$route, $title, $group, $icon]) {
            if (Route::has($route) && PageAccessCatalog::userCanRoute($user, $route)) {
                $cards[] = compact('route', 'title', 'group', 'icon') + ['url' => route($route), 'primary' => false];
            }
        }
        // These modules use their own authorization, rather than page ownership.
        if (Route::has('commercial.customers.index') && app(CustomerWorkspace::class)->canAccess($user)) {
            $cards[] = ['route' => 'commercial.customers.index', 'title' => 'مشتریان من',
                'group' => 'فروش', 'icon' => 'people', 'primary' => false, 'url' => route('commercial.customers.index')];
        }
        if (Route::has('commercial.satisfaction.index') && $user->hasPermission('commercial.satisfaction.manage')) {
            $cards[] = ['route' => 'commercial.satisfaction.index', 'title' => 'میز تماس',
                'group' => 'فروش', 'icon' => 'calls', 'primary' => false, 'url' => route('commercial.satisfaction.index')];
        }
        if (Route::has('finance.saeidian-cheques.index')
            && ($user->hasAnyRole(['admin', 'finance']) || $user->can('finance.approve'))) {
            $cards[] = ['route' => 'finance.saeidian-cheques.index', 'title' => 'تقویم مالی آریا',
                'group' => 'مالی', 'icon' => 'calendar', 'primary' => false, 'url' => route('finance.saeidian-cheques.index')];
        }
        $personnel = app(\App\Services\Personnel\PersonnelAccess::class);
        if (Route::has('personnel.leaves.index') && ($personnel->canUse($user, 'leave') || $personnel->canReview($user, 'leave'))) {
            $cards[] = ['route' => 'personnel.leaves.index', 'title' => 'مرخصی‌های پرسنل',
                'group' => 'پرسنل و همکاری', 'icon' => 'calendar', 'primary' => false, 'url' => route('personnel.leaves.index')];
        }
        $tones = ['فروش' => 'blue', 'مالی' => 'mint', 'انبارداری' => 'orange', 'کالاها' => 'violet',
            'پرسنل و همکاری' => 'rose', 'مدیریت' => 'indigo', 'پیکربندی' => 'indigo'];

        return array_map(static function (array $card) use ($tones): array {
            $card['tone'] = $tones[$card['group']] ?? 'indigo';
            return $card;
        }, $cards);
    }

    public function layout(User $user, ?array $catalog = null, ?array $navigation = null): array
    {
        $catalog ??= $this->catalog($user);
        $navigation ??= app(MobileWorkspaceNavigation::class)->forUser($user);
        $allowed = array_column($catalog, 'route');
        // Only rank the defaults. An explicit selection (including an empty one) always wins.
        $priorities = collect($navigation)->sortByDesc('primary')->pluck('route')
            ->intersect($allowed)->reject(fn ($route) => $route === 'correspondence.index')->all();
        $primary = array_column(array_filter($catalog, fn ($card) => $card['primary']), 'route');
        $defaults = array_values(array_unique(array_merge($priorities, $primary)));
        $stored = DB::table('user_dashboard_preferences')->where('user_id', $user->id)->value('shortcuts');
        $selection = $stored === null ? $defaults : json_decode($stored, true);
        if (is_array($selection)) {
            $selection = array_map(
                fn ($route) => $route === 'customers.index' ? 'persons.index' : $route,
                $selection
            );
        }
        return ['selected' => array_values(array_unique(array_filter(is_array($selection) ? $selection : $defaults,
            fn ($id) => is_string($id) && in_array($id, $allowed, true)))), 'defaults' => $defaults];
    }

    /** Every shortcut uses the same page authorization as the sidebar and routes. */
    public function cards(User $user): array
    {
        $definitions = [
            ['preinvoice.create', 'سفارش جدید', 'فروش', 'blue', 'sales', true],
            ...(SalesWorkflow::enabled() ? [['sales-workflow.index', 'صف مدیر فروش', 'فروش', 'mint', 'document', true]] : []),
            ['preinvoice.my.index', 'سفارش‌های من', 'فروش', 'mint', 'document', true],
            ['commercial.sales-activity.index', 'مدیریت فعالیت فروش', 'فروش', 'blue', 'chart', true],
            ['products.index', 'نمایش کالاها', 'کالاها', 'violet', 'products', true],
            ['vouchers.sales.queue', 'صف جمع‌آوری', 'انبارداری', 'orange', 'warehouse', true],
            ['warehouse.shipping.index', 'صف ارسال', 'انبارداری', 'teal', 'shipping', true],
            ['warehouse.daily-sales.index', 'گزارش فروش روز', 'انبارداری', 'rose', 'chart', true],
            ['preinvoice.draft.index', 'تأیید مالی', 'مالی', 'amber', 'document', true],
            ['account-statements.index', 'گردش حساب اشخاص', 'مالی', 'indigo', 'people', true],
            ['finance.reports.index', 'گزارش‌های مالی', 'مالی', 'green', 'chart', true],
            ['stock-thresholds.index', 'آستانه موجودی', 'انبارداری', 'amber', 'products', false],
            ['warehouse-reservations.index', 'رزروهای پیش‌فاکتور', 'انبارداری', 'violet', 'document', false],
            ['warehouse.inbound.index', 'صف ورودی موجودی', 'انبارداری', 'mint', 'warehouse', false],
            ['stocktake.index', 'انبارگردانی', 'انبارداری', 'orange', 'warehouse', false],
            ['persons.index', 'اشخاص و طرف‌حساب‌ها', 'فروش', 'indigo', 'people', false],
            ['invoices.index', 'فاکتورها', 'مالی', 'blue', 'document', false],
            ['purchases.index', 'خرید کالا', 'کالاها', 'green', 'sales', false],
            ['admin.product-exports.index', 'خروجی کالا', 'کالاها', 'teal', 'products', false],
            ['products.price-changes.index', 'تغییر قیمت کالا', 'کالاها', 'orange', 'products', false],
            ['vouchers.index', 'حواله‌های انبار', 'انبارداری', 'blue', 'warehouse', false],
            ['asset.hub', 'امین اموال', 'انبارداری', 'indigo', 'products', false],
            ['vouchers.return-from-sale.index', 'برگشت از فروش', 'فروش', 'rose', 'sales', false],
            ['commercial.invoice-reassignments.index', 'انتقال فاکتور مشتری', 'فروش', 'violet', 'people', false],
            ['categories.index', 'دسته‌بندی کالاها', 'پیکربندی', 'blue', 'products', false],
            ['model-lists.index', 'مدل لیست کالا', 'پیکربندی', 'mint', 'document', false],
            ['shipping-methods.index', 'روش‌های ارسال', 'پیکربندی', 'teal', 'shipping', false],
            ['users.index', 'کاربران و پرسنل', 'مدیریت', 'indigo', 'people', false],
            ['admin.permissions.index', 'دسترسی کاربران', 'مدیریت', 'amber', 'people', false],
            ['admin.roles.index', 'نقش‌ها', 'مدیریت', 'violet', 'people', false],
            ['activity-logs.index', 'لاگ فعالیت‌ها', 'مدیریت', 'rose', 'document', false],
            ['inventory-webhooks.index', 'همگام‌سازی موجودی', 'پیکربندی', 'green', 'products', false],
        ];
        $cards = [];
        foreach ($definitions as [$route, $title, $group, $tone, $icon, $primary]) {
            if (! Route::has($route) || ! PageAccessCatalog::userCanRoute($user, $route)) {
                continue;
            }
            $cards[] = compact('route', 'title', 'group', 'tone', 'icon', 'primary') + ['url' => route($route)];
        }

        // Small workspaces show all shortcuts immediately; larger ones stay compact.
        if (count($cards) <= 12) {
            foreach ($cards as &$card) {
                $card['primary'] = true;
            }
            unset($card);
        }

        // Correspondence has its own active-ERP policy, shared with the sidebar.
        // Keep this shortcut in Other access even for compact workspaces.
        if (Route::has('correspondence.index') && Eligibility::allows($user)) {
            $cards[] = [
                'route' => 'correspondence.index',
                'title' => 'مکاتبات اداری',
                'group' => 'پرسنل و همکاری',
                'tone' => 'indigo',
                'icon' => 'document',
                'primary' => false,
                'url' => route('correspondence.index'),
            ];
        }

        return $cards;
    }

    public function attention(User $user): array
    {
        $attention = [];
        foreach ([
            ['manager', 'پیش‌فاکتور در انتظار مدیر فروش', 'sales-workflow.index'],
            ['finance', 'پیش‌فاکتور برای تطبیق اسناد مالی', 'preinvoice.draft.index'],
        ] as [$stage, $title, $route]) {
            if (SalesWorkflow::canReview($user, $stage)) {
                $count = PreinvoiceOrder::awaitingSalesReview($stage)->count();
                if ($count) {
                    $attention[] = ['title' => $title, 'count' => $count, 'url' => route($route)];
                }
            }
        }
        if (! Route::has('preinvoice.my.index') || ! PageAccessCatalog::userCanRoute($user, 'preinvoice.my.index')) {
            return $attention;
        }
        $documents = app(MySalesDocumentsService::class);
        $count = $documents->applyBucket($documents->baseQuery((int) $user->id), MySalesDocumentsService::BUCKET_NEEDS_CORRECTION)
            ->toBase()->getCountForPagination();

        if ($count > 0) {
            $attention[] = [
                'title' => 'سفارش نیازمند بررسی',
                'count' => $count,
                'url' => route('preinvoice.my.index', ['tab' => MySalesDocumentsService::TAB_NEEDS_CORRECTION]),
            ];
        }

        return $attention;
    }
}
