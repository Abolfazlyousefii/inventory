<?php

namespace App\Support;

use App\Models\User;

/** Separate operational queues without changing a user's other ERP permissions. */
final class SalesQueueAccess
{
    private const PAGES = [
        'page.sales.manager_review', 'page.sales.preinvoice_finance_review',
        'page.warehouse.collection', 'page.warehouse.shipping',
    ];

    public static function separate(): bool
    {
        return config('sales_workflow.separate_queues') === true && SalesWorkflow::enabled();
    }

    /** Null leaves unrelated pages and shared read-only document routes to the normal catalog. */
    public static function route(User $user, ?string $route): ?bool
    {
        if (! self::separate()) {
            return null;
        }
        // The legacy form can post stock changes and shipping status in one operation.
        if (in_array($route, ['vouchers.sale-delivery.edit', 'vouchers.sale-delivery.update'], true)) {
            return false;
        }
        $pages = PageAccessCatalog::permissionsForRoute($route);
        if (! $pages || array_diff($pages, self::PAGES)) {
            return null;
        }
        foreach ($pages as $page) {
            if (self::page($user, $page)) {
                return true;
            }
        }

        return false;
    }

    public static function permission(User $user, string $key): ?bool
    {
        // A queue assignment never grants an additional action such as changing prices.
        $actionPage = match ($key) {
            'preinvoices.finance.confirm', 'preinvoices.finance.cancel' => 'page.sales.preinvoice_finance_review',
            'warehouse.collection.receive', 'warehouse.collection.start', 'warehouse.collection.edit',
            'warehouse.collection.adjust_price', 'warehouse.collection.submit_reapproval' => 'page.warehouse.collection',
            'warehouse.shipping.ship' => 'page.warehouse.shipping',
            default => null,
        };
        if ($actionPage !== null) {
            return self::page($user, $actionPage) === false ? false : null;
        }

        $page = match ($key) {
            'preinvoices.finance.view' => 'page.sales.preinvoice_finance_review',
            'warehouse.collection.queue.view', 'warehouse.collection.view' => 'page.warehouse.collection',
            'warehouse.shipping.queue.view', 'warehouse.shipping.view' => 'page.warehouse.shipping',
            default => $key,
        };

        return self::page($user, $page);
    }

    public static function page(User $user, string $page): ?bool
    {
        if (! in_array($page, self::PAGES, true) || ! self::separate()) {
            return null;
        }
        if (! $user->is_active || ! $user->can_access_erp
            || ($page === 'page.sales.preinvoice_finance_review' && AccountStatementAccess::readOnly($user))
            || ($page === 'page.warehouse.collection' && WarehouseVoucherAccess::restricted($user))) {
            return false;
        }
        $id = (int) $user->getKey();
        $assignments = config('sales_workflow.queue_assignments', []);
        if (in_array($id, config('sales_workflow.queue_supervisors', []), true)
            || in_array($id, $assignments[$page] ?? [], true)) {
            return true;
        }

        // A shared Admin role, wildcard or generic invoice permission is not a queue assignment.
        if ($user->permissions->contains('key', $page)) {
            return true;
        }
        $user->loadMissing('roles.permissions');
        return $user->roles->contains(fn ($role) => ! in_array($role->name, PermissionCatalog::administratorRoles(), true)
            && $role->permissions->contains('key', $page));
    }
}
