<?php

namespace App\Services;

use App\Models\User;
use App\Services\Correspondence\Eligibility;
use App\Support\AccountStatementAccess;
use App\Support\PageAccessCatalog;
use App\Support\PermissionCatalog;
use App\Support\SalesWorkflow;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

final class MobileWorkspaceNavigation
{
    /** Key, icon and active state stay stable even when the remaining slots change. */
    private const LINKS = [
        'home' => ['dashboard', 'خانه'],
        'customers' => ['commercial.customers.index', 'مشتریان من', 'commercial.customers.show', 'commercial.customers.document*'],
        'create' => ['preinvoice.create', 'ثبت سفارش'],
        'orders' => ['preinvoice.my.index', 'سفارش‌ها', 'preinvoice.my.*'],
        'calls' => ['commercial.satisfaction.index', 'میز تماس', 'commercial.satisfaction.*'],
        'collection' => ['vouchers.sales.queue', 'جمع‌آوری', 'vouchers.sales.queue.*'],
        'shipping' => ['warehouse.shipping.index', 'ارسال بار', 'warehouse.shipping.*'],
        'finance' => ['preinvoice.draft.index', 'تأیید مالی', 'preinvoice.draft.*'],
        'accounts' => ['account-statements.index', 'گردش حساب', 'account-statements.*'],
        'management' => ['commercial.sales-activity.index', 'فعالیت فروش', 'commercial.sales-activity.*'],
        'reviews' => ['sales-workflow.index', 'مدیر فروش', 'sales-workflow.*'],
        'products' => ['products.index', 'کالاها', 'products.*'],
        'invoices' => ['invoices.index', 'فاکتورها', 'invoices.*'],
        'inbox' => ['correspondence.index', 'مکاتبات', 'correspondence.*'],
        'tasks' => ['dashboard', 'کارهای من'],
    ];

    public function forUser(User $user, ?string $currentRoute = null): array
    {
        if (! Eligibility::allows($user)) {
            return [];
        }

        $user = clone $user;
        $user->loadMissing(['permissions', 'roles.permissions']);
        $home = Route::has('dashboard') && PermissionCatalog::userHasPermission($user, 'dashboard.view');
        // Check each destination at most once per render. No user/permissions cache across requests.
        $allowed = [];
        $can = function (string $key) use ($user, &$allowed): bool {
            return $allowed[$key] ??= $this->allows($user, $key);
        };
        $middle = [];
        foreach ($this->priorities($user, $can) as $key) {
            if ($can($key)) {
                $middle[] = $key;
                if (count($middle) === 3) {
                    break;
                }
            }
        }

        // Place the highest-priority destination in the center. Never add a disabled placeholder.
        if (count($middle) === 3) {
            [$middle[0], $middle[1]] = [$middle[1], $middle[0]];
        } elseif ($home && count($middle) === 2) {
            array_pop($middle);
        }
        $keys = $home ? ['home', ...$middle, 'tasks'] : $middle;
        if (count($keys) < 2) {
            return [];
        }

        $currentRoute ??= request()->route()?->getName();
        if ($currentRoute === 'sales-workflow.show' && data_get(request()->route('order'), 'sales_stage') === 'finance') {
            $currentRoute = 'preinvoice.draft.index';
        }
        $primary = count($keys) % 2 ? $keys[intdiv(count($keys), 2)] : null;
        $items = [];
        foreach ($keys as $key) {
            [$route, $label] = self::LINKS[$key];
            $patterns = [$route, ...array_slice(self::LINKS[$key], 2)];
            $items[] = [
                'key' => $key, 'route' => $route, 'label' => $label, 'icon' => $key,
                'url' => route($route).($key === 'tasks' ? '#wp-call-tasks' : ''),
                'primary' => $key === $primary,
                'active' => $key !== 'tasks' && Str::is($patterns, $currentRoute ?? ''),
            ];
        }

        return $items;
    }

    private function allows(User $user, string $key): bool
    {
        $route = self::LINKS[$key][0];
        if (! Route::has($route)) {
            return false;
        }

        // Commercial screens authorize directly in their controllers, outside the page catalog.
        return match ($key) {
            'customers' => app(CustomerWorkspace::class)->canAccess($user),
            'calls' => $user->hasPermission('commercial.satisfaction.manage'),
            'management' => $user->hasPermission('commercial.sales_activity.view'),
            'reviews' => SalesWorkflow::canReview($user, 'manager'),
            'finance' => ! AccountStatementAccess::readOnly($user) && PageAccessCatalog::userCanRoute($user, $route),
            'create', 'orders' => $user->is_seller && PageAccessCatalog::userCanRoute($user, $route),
            'inbox' => true, // Eligibility::allows above is also the correspondence policy.
            default => PageAccessCatalog::userCanRoute($user, $route),
        };
    }

    /** Departments only rank destinations already granted. Some non-sales staff retain a seller flag. */
    private function priorities(User $user, callable $can): array
    {
        $warehouse = ['collection', 'shipping', 'products', 'inbox'];
        $finance = ['finance', 'accounts', 'invoices', 'inbox'];
        $manager = ['reviews', 'management', 'orders', 'customers', 'inbox'];
        $desk = ['calls', 'customers', 'inbox', 'products'];
        $department = trim((string) $user->department);
        $admin = $user->isAdministrator();
        $assigned = static fn (string $queue): bool => config('sales_workflow.separate_queues')
            && in_array((int) $user->id, config('sales_workflow.queue_assignments', [])[$queue] ?? [], true);

        return match (true) {
            $assigned('page.sales.manager_review') && $can('reviews') => $manager,
            $assigned('page.sales.preinvoice_finance_review') && $can('finance') => $finance,
            str_contains($department, 'انبار') && ($can('collection') || $can('shipping')) => $warehouse,
            str_contains($department, 'مالی') && ($can('finance') || $can('accounts') || $can('invoices')) => $finance,
            ! $admin && in_array((int) $user->id, config('call_referrals.operator_ids', []), true) && $can('calls') => $desk,
            ! $admin && $can('reviews') => $manager,
            $can('create') => ['create', 'customers', 'orders', 'products', 'inbox'],
            $can('reviews') || $can('management') => $manager,
            $can('collection') || $can('shipping') => $warehouse,
            $can('finance') || $can('invoices') => $finance,
            $can('calls') => $desk,
            default => ['orders', 'products', 'customers', 'inbox', 'accounts'],
        };
    }
}
