<?php
    $currentRouteName = request()->route()?->getName() ?? '';

    $isRoute = static fn(string ...$patterns): bool => Str::is($patterns, $currentRouteName);
    $is = static fn(string ...$patterns): string => $isRoute(...$patterns) ? 'active' : '';
    $isPath = static fn(string ...$patterns): bool => request()->is(...$patterns);
    $pathActive = static fn(string ...$patterns): string => $isPath(...$patterns) ? 'active' : '';

    $productsActive = $isRoute('products.index', 'products.create', 'products.price-changes.*', 'purchases.*', 'admin.product-exports.*', 'product-deactivation-documents.*')
        || $isPath('products', 'products/create', 'products/price-changes', 'products/price-changes/*', 'purchases', 'purchases/*', 'admin/product-exports', 'admin/product-exports/*', 'product-deactivation-documents', 'product-deactivation-documents/*');

    $isSalesReturnRoute = $isRoute('vouchers.return-from-sale.*') || $isPath('vouchers/section/return-from-sale', 'vouchers/section/return-from-sale/*');

    $warehouseActive = ! $isSalesReturnRoute && (
        $isRoute('warehouse.sales-limits.*','warehouse.daily-sales.*', 'vouchers.*', 'sales-returns.*', 'warehouse.shipping.*', 'warehouse.inbound.*', 'warehouse-reservations.*', 'stocktake.*', 'stocktake.index', 'asset.*')
        || $isPath('vouchers', 'vouchers/*', 'sales-returns', 'sales-returns/*', 'warehouse/shipping', 'warehouse/shipping/*', 'warehouse/inbound-queue', 'warehouse/inbound-queue/*', 'warehouse-reservations', 'warehouse-reservations/*', 'warehouse/asset-trustee', 'warehouse/asset-trustee/*', 'stocktake', 'stocktake/*')
    );

    $reviewingReceipts = $isRoute('sales-workflow.show') && request()->route('order')?->sales_stage === 'finance';
    $reviewingTerms = $isRoute('sales-workflow.*') && ! $reviewingReceipts;
    $salesActive = $reviewingTerms || $isSalesReturnRoute || $isRoute('sales-returns.*', 'preinvoice.create', 'preinvoice.my.*', 'persons.*', 'commercial.invoice-reassignments.*', 'commercial.customers.*', 'commercial.transfers.*', 'commercial.followups.*', 'commercial.sales-activity.*', 'commercial.special-sales.*', 'commercial.satisfaction.*');
    $financeOperationsActive = $isRoute('finance.operations.*', 'finance.reports.payment-calculator.*', 'finance.saeidian-cheques.*');
    $financeReportsActive = $isRoute('finance.reports.*') && ! $financeOperationsActive;
    $financeActive = $reviewingReceipts || $financeOperationsActive || $financeReportsActive || $isRoute('preinvoice.draft.*', 'account-statements.*', 'invoices.*', 'finance.cheques.*');
    $personnelActive = $isRoute('users.*', 'admin.permissions.*', 'admin.roles.*', 'admin.personnel.*', 'personnel.*', 'correspondence.*', 'learning.*');
    $diamondActive = $isRoute('sales-credit.index', 'sales-credit.edit', 'sales-credit.update');
    $showDiamond = auth()->check() && \App\Support\PageAccessCatalog::userCanRoute(auth()->user(), 'sales-credit.index')
        && \App\Support\DiamondCustomers::ready();
    $configActive = $diamondActive || $isRoute('categories.*', 'model-lists.*', 'shipping-methods.*', 'activity-logs.*', 'inventory-webhooks.*', 'admin.invoice-payment-settings.*', 'admin.cny-pricing.*');
    $correspondenceUser = auth()->user();
    $salesQueueCounts = app(\App\Services\SalesQueueCounts::class)->forUser(auth()->user());
    $correspondenceVisible = $correspondenceUser instanceof \App\Models\User
        && \App\Services\Correspondence\Eligibility::allows($correspondenceUser);
    $correspondenceCount = $correspondenceVisible
        ? ($correspondenceUnreadCount ?? $correspondencePopup['count'] ?? app(\App\Services\Correspondence\UnreadCorrespondence::class)->count($correspondenceUser)) : 0;
    $correspondenceCountText = strtr((string) $correspondenceCount, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    $correspondenceBadgeText = $correspondenceCount > 99 ? '۹۹+' : $correspondenceCountText;
    $quotaApproverVisible = $correspondenceUser instanceof \App\Models\User && app(\App\Services\SalesQuotaAccess::class)->canApprove($correspondenceUser);
    $specialSalesVisible = $quotaApproverVisible || ($correspondenceUser instanceof \App\Models\User && app(\App\Services\SalesQuotaAccess::class)->isExecutive($correspondenceUser));
    $quotaPendingCount = $specialSalesVisible ? app(\App\Services\SalesQuotaApprovalService::class)->pendingCount($correspondenceUser) : 0;
    $quotaPendingBadge = $quotaPendingCount > 99 ? '۹۹+' : strtr((string) $quotaPendingCount, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    $leaveMenuVisible = $correspondenceUser instanceof \App\Models\User && (
        \App\Support\PermissionCatalog::userHasPermission($correspondenceUser, 'personnel.leaves.use')
        || \App\Support\PermissionCatalog::userHasPermission($correspondenceUser, 'personnel.leaves.review')
    );
    $unseenLeaveCount = $leaveMenuVisible
        ? app(\App\Services\Personnel\LeaveDecisionActions::class)->unseenCount($correspondenceUser)
        : 0;
    $unseenLeaveCountText = strtr((string) $unseenLeaveCount, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    $unseenLeaveBadgeText = $unseenLeaveCount > 99 ? '۹۹+' : $unseenLeaveCountText;
    $personnelAttentionCount = $correspondenceCount + $unseenLeaveCount;
    $personnelAttentionCountText = strtr((string) $personnelAttentionCount, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    $personnelAttentionBadgeText = $personnelAttentionCount > 99 ? '۹۹+' : $personnelAttentionCountText;
    $personnelPermissions = ['users.view', 'permissions.view', 'roles.view', 'personnel.leaves.use', 'personnel.leaves.review', 'personnel.reports.use', 'personnel.reports.review', 'personnel.payment-requests.use', 'personnel.payment-requests.review'];
    $learningMenuVisible = $correspondenceUser instanceof \App\Models\User
        && $correspondenceUser->is_active !== false
        && $correspondenceUser->can_access_erp !== false;
    $personnelVisible = $learningMenuVisible || $correspondenceVisible || collect($personnelPermissions)->contains(
        fn (string $permission): bool => \App\Support\PermissionCatalog::userHasPermission(auth()->user(), $permission)
    );

    $initialOpenSection = match (true) {
        $productsActive => 'products',
        $warehouseActive => 'warehouse',
        $salesActive => 'sales',
        $financeActive => 'finance',
        $personnelActive => 'personnel',
        $configActive => 'config',
        default => null,
    };
?>

<svg class="sidebar-symbols" aria-hidden="true" focusable="false">
    <symbol id="sidebar-icon-dashboard" viewBox="0 0 24 24">
        <g fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
            <rect x="3" y="3" width="8" height="8" rx="1.8"/>
            <rect x="13" y="3" width="8" height="5" rx="1.8"/>
            <rect x="13" y="10" width="8" height="11" rx="1.8"/>
            <rect x="3" y="13" width="8" height="8" rx="1.8"/>
        </g>
    </symbol>
    <symbol id="sidebar-icon-products" viewBox="0 0 24 24">
        <g fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
            <path d="m12 3 8.5 4.5L12 12 3.5 7.5 12 3Z"/>
            <path d="M3.5 7.5V17L12 21l8.5-4V7.5M12 12v9"/>
            <path d="m7.7 5.3 8.6 4.5"/>
        </g>
    </symbol>
    <symbol id="sidebar-icon-warehouse" viewBox="0 0 24 24">
        <g fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
            <path d="M3 10 12 4l9 6v10H3V10Z"/>
            <path d="M7 20v-7h10v7M8 9.5h.01M12 9.5h.01M16 9.5h.01"/>
            <path d="M9 13v7m6-7v7"/>
        </g>
    </symbol>
    <symbol id="sidebar-icon-sales" viewBox="0 0 24 24">
        <g fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
            <path d="M5 8h14l1 13H4L5 8Z"/>
            <path d="M9 8V6a3 3 0 0 1 6 0v2"/>
            <path d="M9 12h.01M15 12h.01"/>
        </g>
    </symbol>
    <symbol id="sidebar-icon-finance" viewBox="0 0 24 24">
        <g fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
            <path d="M5 6.5h14a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-11a1 1 0 0 1 1-1Z"/>
            <path d="M3 9h18M7 6.5v-2a1.5 1.5 0 0 1 1.5-1.5H16"/>
            <path d="M16 14h.01"/>
        </g>
    </symbol>
    <symbol id="sidebar-icon-personnel" viewBox="0 0 24 24">
        <g fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
            <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/>
            <circle cx="9" cy="7" r="4"/>
            <path d="M22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>
        </g>
    </symbol>
    <symbol id="sidebar-icon-config" viewBox="0 0 24 24">
        <g fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
            <path d="M4 6h16M4 12h16M4 18h16"/>
            <circle cx="8" cy="6" r="2"/>
            <circle cx="15" cy="12" r="2"/>
            <circle cx="10" cy="18" r="2"/>
        </g>
    </symbol>
</svg>

<div class="sidebar-backdrop" id="sidebarBackdrop"></div>

<aside class="app-sidebar"
       id="appSidebar"
       data-initial-open-section="<?php echo e($initialOpenSection); ?>"
       aria-label="منوی اصلی">
    <div class="sidebar-scroll">
        <div class="app-sidebar__mobile-head">
            <img class="app-sidebar__logo" src="<?php echo e(asset('logo.png')); ?>" alt="<?php echo e(config('app.name')); ?>">
            <div class="app-sidebar__mobile-copy">
                <span class="app-sidebar__title"><?php echo e(config('app.name', 'نرم افزار داخلی آریا گستر')); ?></span>
                <span class="app-sidebar__subtitle">مدیریت موجودی و گردش کالا</span>
            </div>
            <button type="button" class="sidebar-close-btn" id="sidebarCloseBtn" aria-label="بستن منو">
                <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                    <path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                </svg>
            </button>
        </div>

        <div class="app-sidebar__brand">
            <img class="app-sidebar__logo" src="<?php echo e(asset('logo.png')); ?>" alt="<?php echo e(config('app.name')); ?>">
            <div class="app-sidebar__brand-copy">
                <span class="app-sidebar__title"><?php echo e(config('app.name', 'نرم افزار داخلی آریا گستر')); ?></span>
                <span class="app-sidebar__subtitle">مدیریت موجودی و گردش کالا</span>
            </div>
        </div>

        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'dashboard.view')): ?>
            <a class="sidebar-section-title sidebar-section-link <?php echo e($isRoute('dashboard') ? 'is-active' : ''); ?>"
               href="<?php echo e(route('dashboard')); ?>"
               title="داشبورد">
                <span class="sidebar-section-main">
                    <svg class="sidebar-icon" aria-hidden="true" focusable="false"><use href="#sidebar-icon-dashboard"/></svg>
                    <span class="sidebar-label">داشبورد</span>
                </span>
            </a>
        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>

        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canAnyPermission', ['products.view','products.create','stock_in.view','products.price_changes.view','products.export','products.change_status'])): ?>
            <div class="sidebar-accordion-item <?php echo e($productsActive ? 'is-open' : ''); ?>" data-accordion-section="products">
                <button type="button"
                        class="sidebar-section-title sidebar-accordion-trigger <?php echo e($productsActive ? 'is-active' : ''); ?>"
                        data-accordion-trigger
                        aria-expanded="<?php echo e($productsActive ? 'true' : 'false'); ?>"
                        title="<?php echo e(config('learning.sidebar_sections.products')); ?>">
                    <span class="sidebar-section-main">
                        <svg class="sidebar-icon" aria-hidden="true" focusable="false"><use href="#sidebar-icon-products"/></svg>
                        <span class="sidebar-label"><?php echo e(config('learning.sidebar_sections.products')); ?></span>
                    </span>
                    <svg class="sidebar-accordion-trigger-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <path d="M6 9l6 6 6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </button>
                <div class="sidebar-accordion-panel" data-accordion-panel>
                    <div class="sidebar-submenu">
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'products.view')): ?>
                            <a class="sidebar-sublink <?php echo e($is('products.index')); ?>" href="<?php echo e(route('products.index')); ?>">نمایش کالاها</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'products.create')): ?>
                            <a class="sidebar-sublink <?php echo e($is('products.create')); ?>" href="<?php echo e(route('products.create')); ?>">تعریف کالا</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'stock_in.view')): ?>
                            <a class="sidebar-sublink <?php echo e($is('purchases.*')); ?>" href="<?php echo e(route('purchases.index')); ?>">خرید کالا</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>

                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'products.price_changes.view')): ?>
                            <a class="sidebar-sublink <?php echo e($is('products.price-changes.*') ?: $pathActive('products/price-changes', 'products/price-changes/*')); ?>" href="<?php echo e(route('products.price-changes.index')); ?>">تغییر قیمت کالا</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'products.export')): ?>
                            <a class="sidebar-sublink <?php echo e($is('admin.product-exports.*')); ?>" href="<?php echo e(route('admin.product-exports.index')); ?>">خروجی کالا</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'products.change_status')): ?>
                            <a class="sidebar-sublink <?php echo e($is('product-deactivation-documents.*')); ?>" href="<?php echo e(route('product-deactivation-documents.index')); ?>">مدیریت وضعیت فروش</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>

        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canAnyPermission', ['page.warehouse.sales_limits','page.warehouse.daily_sales','issues.view','warehouse.collection.queue.view','warehouse.shipping.queue.view','warehouse_reservations.view','page.warehouse.inbound_queue','inventory.count.view','assets.view','warehouse_map.view'])): ?>
            <div class="sidebar-accordion-item <?php echo e($warehouseActive ? 'is-open' : ''); ?>" data-accordion-section="warehouse">
                <button type="button"
                        class="sidebar-section-title sidebar-accordion-trigger <?php echo e($warehouseActive ? 'is-active' : ''); ?>"
                        data-accordion-trigger
                        aria-expanded="<?php echo e($warehouseActive ? 'true' : 'false'); ?>"
                        title="<?php echo e(config('learning.sidebar_sections.warehouse')); ?>">
                    <span class="sidebar-section-main">
                        <svg class="sidebar-icon" aria-hidden="true" focusable="false"><use href="#sidebar-icon-warehouse"/></svg>
                        <span class="sidebar-label"><?php echo e(config('learning.sidebar_sections.warehouse')); ?></span>
                    </span>
                    <svg class="sidebar-accordion-trigger-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <path d="M6 9l6 6 6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </button>
                <div class="sidebar-accordion-panel" data-accordion-panel>
                    <div class="sidebar-submenu">
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'issues.view')): ?>
                            <a class="sidebar-sublink <?php echo e($isRoute('vouchers.sales.queue', 'vouchers.sales.queue.*') || $isPath('vouchers/sales/queue', 'vouchers/sales/queue/*') ? '' : ($is('vouchers.*') ?: $pathActive('vouchers', 'vouchers/*'))); ?>" href="<?php echo e(route('vouchers.index')); ?>">حواله‌های انبار</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'warehouse.collection.queue.view')): ?>
                            <a class="sidebar-sublink <?php echo e($is('vouchers.sales.queue', 'vouchers.sales.queue.*') ?: $pathActive('vouchers/sales/queue', 'vouchers/sales/queue/*')); ?>" href="<?php echo e(route('vouchers.sales.queue')); ?>">صف جمع‌آوری فاکتور
                                <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(isset($salesQueueCounts['collection'])): ?>
                                    <span class="badge rounded-pill bg-primary ms-auto" data-sales-queue="collection"><?php echo e(\App\Support\SalesActivityFormat::number($salesQueueCounts['collection'])); ?></span>
                                <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                            </a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'page.warehouse.inbound_queue')): ?>
                            <a class="sidebar-sublink <?php echo e($is('warehouse.inbound.*') ?: $pathActive('warehouse/inbound-queue', 'warehouse/inbound-queue/*')); ?>" href="<?php echo e(route('warehouse.inbound.index')); ?>">صف ورودی موجودی</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'warehouse.shipping.queue.view')): ?>
                            <a class="sidebar-sublink <?php echo e($is('warehouse.shipping.*') ?: $pathActive('warehouse/shipping', 'warehouse/shipping/*')); ?>" href="<?php echo e(route('warehouse.shipping.index')); ?>">صف ارسال فاکتور
                                <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(isset($salesQueueCounts['shipping'])): ?>
                                    <span class="badge rounded-pill bg-primary ms-auto" data-sales-queue="shipping"><?php echo e(\App\Support\SalesActivityFormat::number($salesQueueCounts['shipping'])); ?></span>
                                <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                            </a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'warehouse_reservations.view')): ?>
                            <a class="sidebar-sublink <?php echo e($is('warehouse-reservations.*') ?: $pathActive('warehouse-reservations', 'warehouse-reservations/*')); ?>" href="<?php echo e(route('warehouse-reservations.index')); ?>">مدیریت رزرو موجودی</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'page.warehouse.sales_limits')): ?>
                            <a class="sidebar-sublink <?php echo e($is('warehouse.sales-limits.*')); ?>" href="<?php echo e(route('warehouse.sales-limits.index')); ?>">سهمیه و حدود فروش کالا</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'page.warehouse.daily_sales')): ?>
                            <a class="sidebar-sublink <?php echo e($is('warehouse.daily-sales.*')); ?>" href="<?php echo e(route('warehouse.daily-sales.index')); ?>">گزارش فروش روز</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'assets.view')): ?>
                            <a class="sidebar-sublink <?php echo e($is('asset.*') ?: $pathActive('warehouse/asset-trustee', 'warehouse/asset-trustee/*')); ?>" href="<?php echo e(route('asset.hub')); ?>">امین اموال</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'inventory.count.view')): ?>
                            <a class="sidebar-sublink <?php echo e($is('stocktake.*', 'stocktake.index') ?: $pathActive('stocktake', 'stocktake/*')); ?>" href="<?php echo e(route('stocktake.index')); ?>">انبارگردانی</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>

        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canAnyPermission', ['preinvoices.create','preinvoices.own.view','page.sales.manager_review','customers.view','page.sales.returns','page.commercial.invoice_reassignments','commercial.customers.transfer','commercial.satisfaction.manage','commercial.sales_activity.view'])): ?>
            <div class="sidebar-accordion-item <?php echo e($salesActive ? 'is-open' : ''); ?>" data-accordion-section="sales">
                <button type="button"
                        class="sidebar-section-title sidebar-accordion-trigger <?php echo e($salesActive ? 'is-active' : ''); ?>"
                        data-accordion-trigger
                        aria-expanded="<?php echo e($salesActive ? 'true' : 'false'); ?>"
                        title="<?php echo e(config('learning.sidebar_sections.sales')); ?>">
                    <span class="sidebar-section-main">
                        <svg class="sidebar-icon" aria-hidden="true" focusable="false"><use href="#sidebar-icon-sales"/></svg>
                        <span class="sidebar-label"><?php echo e(config('learning.sidebar_sections.sales')); ?></span>
                    </span>
                    <svg class="sidebar-accordion-trigger-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <path d="M6 9l6 6 6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </button>
                <div class="sidebar-accordion-panel" data-accordion-panel>
                    <div class="sidebar-submenu">
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'preinvoices.create')): ?>
                            <a class="sidebar-sublink <?php echo e($is('preinvoice.create')); ?>" href="<?php echo e(route('preinvoice.create')); ?>">ثبت پیش‌فاکتور</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(\App\Support\SalesWorkflow::enabled()): ?>
                            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'page.sales.manager_review')): ?>
                                <a class="sidebar-sublink <?php echo e($reviewingTerms ? 'active' : ''); ?>" href="<?php echo e(route('sales-workflow.index')); ?>">صف مدیر فروش
                                    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(isset($salesQueueCounts['manager'])): ?>
                                        <span class="badge rounded-pill bg-primary ms-auto" data-sales-queue="manager"><?php echo e(\App\Support\SalesActivityFormat::number($salesQueueCounts['manager'])); ?></span>
                                    <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                                </a>
                            <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'preinvoices.own.view')): ?>
                            <a class="sidebar-sublink <?php echo e($is('preinvoice.my.*')); ?>" href="<?php echo e(route('preinvoice.my.index')); ?>">فاکتورها و پیش‌فاکتورهای من</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canAnyPermission', ['preinvoices.create','preinvoices.own.view','commercial.customers.transfer'])): ?>
                            <a class="sidebar-sublink <?php echo e($is('commercial.customers.index')); ?>" href="<?php echo e(route('commercial.customers.index')); ?>">مشتریان من</a>
                            <a class="sidebar-sublink <?php echo e($is('commercial.followups.*', 'commercial.sales-activity.personal')); ?>" href="<?php echo e(route('commercial.sales-activity.personal')); ?>">پیگیری‌های من و تقویم</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(\App\Support\PermissionCatalog::userHasPermission(auth()->user(), 'commercial.sales_activity.view') || $quotaApproverVisible): ?>
                            <a class="sidebar-sublink <?php echo e($is('commercial.sales-activity.index')); ?>" href="<?php echo e(route('commercial.sales-activity.index', $quotaApproverVisible && !\App\Support\PermissionCatalog::userHasPermission(auth()->user(), 'commercial.sales_activity.view') ? ['tab'=>'quota_requests'] : [])); ?>">
                                مدیریت فعالیت فروش
                            </a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($specialSalesVisible): ?>
                            <a class="sidebar-sublink <?php echo e($is('commercial.special-sales.*')); ?>" href="<?php echo e(route('commercial.special-sales.index')); ?>">
                                فروش ویژه <span class="sidebar-correspondence-badge sidebar-correspondence-badge--child" data-sales-quota-badge data-sales-quota-pending-count data-endpoint="<?php echo e(route('commercial.sales-activity.quota-requests.pending-count')); ?>" <?php if($quotaPendingCount === 0): ?> hidden <?php endif; ?>><?php echo e($quotaPendingBadge); ?></span>
                            </a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'commercial.satisfaction.manage')): ?>
                            <a class="sidebar-sublink <?php echo e($is('commercial.satisfaction.*')); ?>" href="<?php echo e(route('commercial.satisfaction.index')); ?>" title="ثبت رضایت مشتریان و پیگیری خرید">تماس و پیگیری مشتریان</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'customers.view')): ?>
                            <a class="sidebar-sublink <?php echo e($is('persons.*')); ?>" href="<?php echo e(route('persons.index')); ?>">اشخاص و طرف‌حساب‌ها</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canAnyPermission', ['page.commercial.invoice_reassignments','commercial.customers.transfer'])): ?>
                            <a class="sidebar-sublink <?php echo e($is('commercial.transfers.*', 'commercial.invoice-reassignments.*', 'commercial.customers.transfers')); ?>" href="<?php echo e(route('commercial.transfers.index')); ?>">اسناد انتقال مشتری و فاکتور</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>

        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canAnyPermission', ['preinvoices.finance.view','account_statements.view','invoices.view','cheques.view','finance.reports.view'])): ?>
            <?php
                $chequeReminders = app(\App\Services\ChequeFollowUpSummary::class)->sidebar(auth()->user());
            ?>
            <div class="sidebar-accordion-item <?php echo e($financeActive ? 'is-open' : ''); ?>" data-accordion-section="finance">
                <button type="button"
                        class="sidebar-section-title sidebar-accordion-trigger <?php echo e($financeActive ? 'is-active' : ''); ?>"
                        data-accordion-trigger
                        aria-expanded="<?php echo e($financeActive ? 'true' : 'false'); ?>"
                        title="<?php echo e(config('learning.sidebar_sections.finance')); ?>">
                    <span class="sidebar-section-main">
                        <span class="sidebar-finance-icon">
                            <svg class="sidebar-icon" aria-hidden="true" focusable="false"><use href="#sidebar-icon-finance"/></svg>
                            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($chequeReminders): ?>
                                <span class="sidebar-cheque-badge" title="<?php echo e(\App\Support\SalesActivityFormat::number($chequeReminders['count'])); ?> چک نیازمند پیگیری"
                                      aria-label="<?php echo e(\App\Support\SalesActivityFormat::number($chequeReminders['count'])); ?> چک نیازمند پیگیری"><?php echo e($chequeReminders['count'] > 99 ? '۹۹+' : \App\Support\SalesActivityFormat::number($chequeReminders['count'])); ?></span>
                            <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        </span>
                        <span class="sidebar-label"><?php echo e(config('learning.sidebar_sections.finance')); ?></span>
                    </span>
                    <svg class="sidebar-accordion-trigger-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <path d="M6 9l6 6 6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </button>
                <div class="sidebar-accordion-panel" data-accordion-panel>
                    <div class="sidebar-submenu">
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'preinvoices.finance.view')): ?>
                            <a class="sidebar-sublink <?php echo e($reviewingReceipts ? 'active' : $is('preinvoice.draft.*')); ?>" href="<?php echo e(route('preinvoice.draft.index')); ?>">در انتظار تایید مالی
                                <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(isset($salesQueueCounts['finance'])): ?>
                                    <span class="badge rounded-pill bg-primary ms-auto" data-sales-queue="finance"><?php echo e(\App\Support\SalesActivityFormat::number($salesQueueCounts['finance'])); ?></span>
                                <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                            </a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'account_statements.view')): ?>
                            <a class="sidebar-sublink <?php echo e($is('account-statements.*')); ?>" href="<?php echo e(route('account-statements.index')); ?>">گردش حساب اشخاص</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'invoices.view')): ?>
                            <a class="sidebar-sublink <?php echo e($is('invoices.*')); ?>" href="<?php echo e(route('invoices.index')); ?>">فاکتورها</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'cheques.view')): ?>
                            <a class="sidebar-sublink <?php echo e($is('finance.cheques.*')); ?>" href="<?php echo e(route('finance.cheques.index')); ?>">چک‌های دریافتی</a>
                            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($chequeReminders): ?>
                                <div class="sidebar-cheque-reminders" data-cheque-reminders role="group" aria-label="چک‌های نیازمند پیگیری">
                                    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__currentLoopData = $chequeReminders['groups']; $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $group => $bucket): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
                                        <?php if(!$bucket['count']): ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?><?php continue; ?><?php endif; ?>
                                        <?php
                                            $target = $group === 'unallocated' ? ['link' => $group] : ['due' => $group];
                                            $caption = $group === 'unallocated' ? 'بدون ارجاع' : \App\Services\ReceivedChequeRegister::DUE[$group];
                                            $hint = $caption.' · '.\App\Support\SalesActivityFormat::number($bucket['count']).' چک · '.\App\Support\SalesActivityFormat::number($bucket['amount']).' ریال';
                                        ?>
                                        <a href="<?php echo e(route('finance.cheques.index', $target)); ?>" data-group="<?php echo e($group); ?>" title="<?php echo e($hint); ?>" aria-label="<?php echo e($hint); ?>">
                                            <span><?php echo e($caption); ?></span><b><?php echo e(\App\Support\SalesActivityFormat::number($bucket['count'])); ?></b>
                                        </a>
                                    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
                                </div>
                            <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'finance.reports.view')): ?>
                            <a class="sidebar-sublink <?php echo e($financeReportsActive ? 'active' : ''); ?>" href="<?php echo e(route('finance.reports.index')); ?>">گزارش مالی</a>
                            <a class="sidebar-sublink <?php echo e($financeOperationsActive ? 'active' : ''); ?>" href="<?php echo e(route('finance.operations.index')); ?>">عملیات مالی</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>

        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($personnelVisible): ?>
            <div class="sidebar-accordion-item <?php echo e($personnelActive ? 'is-open' : ''); ?>" data-accordion-section="personnel">
                <button type="button" class="sidebar-section-title sidebar-accordion-trigger <?php echo e($personnelActive ? 'is-active' : ''); ?>" data-accordion-trigger aria-expanded="<?php echo e($personnelActive ? 'true' : 'false'); ?>" title="<?php echo e(config('learning.sidebar_sections.personnel')); ?>">
                    <span class="sidebar-section-main"><span class="sidebar-personnel-icon"><svg class="sidebar-icon" aria-hidden="true" focusable="false"><use href="#sidebar-icon-personnel"/></svg><span class="sidebar-correspondence-badge sidebar-personnel-total-badge" data-personnel-total-badge data-count="<?php echo e($personnelAttentionCount); ?>" title="<?php echo e($personnelAttentionCountText); ?> مورد نیازمند مشاهده در پرسنل و همکاری" aria-label="<?php echo e($personnelAttentionCountText); ?> مورد نیازمند مشاهده در پرسنل و همکاری" <?php if(!$personnelAttentionCount): ?> hidden <?php endif; ?>><?php echo e($personnelAttentionBadgeText); ?></span></span><span class="sidebar-label"><?php echo e(config('learning.sidebar_sections.personnel')); ?></span></span>
                    <svg class="sidebar-accordion-trigger-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M6 9l6 6 6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                </button>
                <div class="sidebar-accordion-panel" data-accordion-panel><div class="sidebar-submenu">
                    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($learningMenuVisible): ?>
                        <a class="sidebar-sublink <?php echo e($is('learning.index', 'learning.course', 'learning.lesson', 'learning.preferences.*')); ?>" href="<?php echo e(route('learning.index')); ?>">
                            آموزش سامانه
                        </a>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($correspondenceUser->isAdministrator()): ?>
                            <a class="sidebar-sublink <?php echo e($is('learning.admin.*')); ?>" href="<?php echo e(route('learning.admin.index')); ?>">مدیریت آموزش</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                    <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canAnyPermission', ['users.view','permissions.view','roles.view'])): ?><a class="sidebar-sublink <?php echo e($is('users.*','admin.permissions.*','admin.roles.*','admin.personnel.*')); ?>" href="<?php echo e(route('users.index')); ?>">مدیریت پرسنل و چارت سازمانی</a><?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canAnyPermission', ['personnel.leaves.use','personnel.leaves.review'])): ?>
                        <a class="sidebar-sublink sidebar-leave-link <?php echo e($is('personnel.leaves.*')); ?>"
                           href="<?php echo e(route('personnel.leaves.index', $unseenLeaveCount ? ['tab' => 'team'] : [])); ?>">
                            <span class="sidebar-leave-label">مرخصی‌های پرسنل</span>
                            <span class="sidebar-leave-badge" data-personnel-leave-badge data-count="<?php echo e($unseenLeaveCount); ?>" role="status" aria-live="polite" aria-atomic="true"
                                  title="<?php echo e($unseenLeaveCountText); ?> درخواست مرخصی مشاهده‌نشده"
                                  aria-label="<?php echo e($unseenLeaveCountText); ?> درخواست مرخصی مشاهده‌نشده"
                                  <?php if(!$unseenLeaveCount): ?> hidden <?php endif; ?>><?php echo e($unseenLeaveBadgeText); ?></span>
                        </a>
                    <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                    
                    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canAnyPermission', ['personnel.reports.use','personnel.reports.review'])): ?><a class="sidebar-sublink <?php echo e($is('personnel.reports.*')); ?>" href="<?php echo e(route('personnel.reports.index')); ?>">گزارش‌های کار</a><?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($correspondenceVisible): ?>
                        <div class="sidebar-correspondence-row">
                            <a class="sidebar-sublink sidebar-correspondence-link <?php echo e($is('correspondence.*','personnel.payments.*','personnel.advances.*','personnel.expenses.*')); ?>" href="<?php echo e(route('correspondence.index')); ?>">مکاتبات اداری</a>
                            <a class="sidebar-correspondence-badge sidebar-correspondence-badge--child" data-correspondence-badge data-count="<?php echo e($correspondenceCount); ?>" href="<?php echo e(route('correspondence.index', ['box'=>'search','attention'=>1])); ?>" title="<?php echo e($correspondenceCountText); ?> مورد نیازمند مشاهده" aria-label="<?php echo e($correspondenceCountText); ?> مورد نیازمند مشاهده" <?php if(!$correspondenceCount): ?> hidden <?php endif; ?>><?php echo e($correspondenceBadgeText); ?></a>
                        </div>
                    <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                </div></div>
            </div>
        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>

        <?php ($canEditInvoiceBank = auth()->user()->hasPermission('settings.edit') && \App\Support\PageAccessCatalog::userCanRoute(auth()->user(), 'admin.invoice-payment-settings.edit')); ?>
        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($showDiamond || $canEditInvoiceBank || \Illuminate\Support\Facades\Blade::check('canAnyPermission', ['categories.view','model_lists.view','shipping_methods.view','logs.view','inventory_webhooks.view','page.settings.cny_pricing'])): ?>
            <div class="sidebar-accordion-item <?php echo e($configActive ? 'is-open' : ''); ?>" data-accordion-section="config">
                <button type="button"
                        class="sidebar-section-title sidebar-accordion-trigger <?php echo e($configActive ? 'is-active' : ''); ?>"
                        data-accordion-trigger
                        aria-expanded="<?php echo e($configActive ? 'true' : 'false'); ?>"
                        title="<?php echo e(config('learning.sidebar_sections.config')); ?>">
                    <span class="sidebar-section-main">
                        <svg class="sidebar-icon" aria-hidden="true" focusable="false"><use href="#sidebar-icon-config"/></svg>
                        <span class="sidebar-label"><?php echo e(config('learning.sidebar_sections.config')); ?></span>
                    </span>
                    <svg class="sidebar-accordion-trigger-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <path d="M6 9l6 6 6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </button>
                <div class="sidebar-accordion-panel" data-accordion-panel>
                    <div class="sidebar-submenu">
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($showDiamond): ?>
                            <a class="sidebar-sublink <?php echo e($diamondActive ? 'active' : ''); ?>" href="<?php echo e(route('sales-credit.index')); ?>">مشتریان دایموند</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'categories.view')): ?>
                            <a class="sidebar-sublink <?php echo e($is('categories.*')); ?>" href="<?php echo e(route('categories.index')); ?>">دسته‌بندی کالاها</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'model_lists.view')): ?>
                            <a class="sidebar-sublink <?php echo e($is('model-lists.*')); ?>" href="<?php echo e(route('model-lists.index')); ?>">مدل لیست کالا</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'shipping_methods.view')): ?>
                            <a class="sidebar-sublink <?php echo e($is('shipping-methods.*')); ?>" href="<?php echo e(route('shipping-methods.index')); ?>">روش‌های ارسال بار</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'logs.view')): ?>
                            <a class="sidebar-sublink <?php echo e($is('activity-logs.*')); ?>" href="<?php echo e(route('activity-logs.index')); ?>">لاگ فعالیت کاربران</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'inventory_webhooks.view')): ?>
                            <a class="sidebar-sublink <?php echo e($is('inventory-webhooks.*')); ?>" href="<?php echo e(route('inventory-webhooks.index')); ?>">مدیریت API موجودی/قیمت</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(\Illuminate\Support\Facades\Route::has('admin.cny-pricing.index')): ?>
                            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if (\Illuminate\Support\Facades\Blade::check('canPermission', 'page.settings.cny_pricing')): ?>
                                <a class="sidebar-sublink <?php echo e($is('admin.cny-pricing.*')); ?>" href="<?php echo e(route('admin.cny-pricing.index')); ?>">قیمت‌گذاری یوآنی</a>
                            <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($canEditInvoiceBank): ?>
                            <a class="sidebar-sublink <?php echo e($is('admin.invoice-payment-settings.*')); ?>" href="<?php echo e(route('admin.invoice-payment-settings.edit')); ?>">اطلاعات واریز فاکتور مشتری</a>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
    </div>
</aside>
<?php /**PATH F:\aria\inv\resources\views/layouts/sidebar.blade.php ENDPATH**/ ?>