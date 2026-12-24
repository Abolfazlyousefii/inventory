@php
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

    $salesActive = $isSalesReturnRoute || $isRoute('sales-returns.*', 'preinvoice.create', 'preinvoice.my.*', 'persons.*', 'commercial.invoice-reassignments.*', 'commercial.customers.*', 'commercial.transfers.*', 'commercial.followups.*', 'commercial.sales-activity.*', 'commercial.satisfaction.*');
    $financeOperationsActive = $isRoute('finance.operations.*', 'finance.reports.payment-calculator.*', 'finance.saeidian-cheques.*');
    $financeReportsActive = $isRoute('finance.reports.*') && ! $financeOperationsActive;
    $financeActive = $financeOperationsActive || $financeReportsActive || $isRoute('preinvoice.draft.*', 'account-statements.*', 'invoices.*', 'finance.cheques.*');
    $personnelActive = $isRoute('users.*', 'admin.permissions.*', 'admin.roles.*', 'admin.personnel.*', 'personnel.*', 'correspondence.*');
    $configActive = $isRoute('categories.*', 'model-lists.*', 'shipping-methods.*', 'activity-logs.*', 'inventory-webhooks.*', 'admin.invoice-payment-settings.*', 'admin.cny-pricing.*');
    $correspondenceUser = auth()->user();
    $correspondenceVisible = $correspondenceUser instanceof \App\Models\User
        && \App\Services\Correspondence\Eligibility::allows($correspondenceUser);
    $correspondenceCount = $correspondenceVisible
        ? ($correspondenceUnreadCount ?? $correspondencePopup['count'] ?? app(\App\Services\Correspondence\UnreadCorrespondence::class)->count($correspondenceUser)) : 0;
    $correspondenceCountText = strtr((string) $correspondenceCount, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    $correspondenceBadgeText = $correspondenceCount > 99 ? '۹۹+' : $correspondenceCountText;
    $leaveMenuVisible = $correspondenceUser instanceof \App\Models\User && (
        \App\Support\PermissionCatalog::userHasPermission($correspondenceUser, 'personnel.leaves.use')
        || \App\Support\PermissionCatalog::userHasPermission($correspondenceUser, 'personnel.leaves.review')
    );
    $pendingLeaveCount = $leaveMenuVisible
        ? app(\App\Services\Personnel\LeaveDecisionActions::class)->pendingCount($correspondenceUser)
        : 0;
    $pendingLeaveCountText = strtr((string) $pendingLeaveCount, ['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹']);
    $pendingLeaveBadgeText = $pendingLeaveCount > 99 ? '۹۹+' : $pendingLeaveCountText;
    $personnelPermissions = ['users.view', 'permissions.view', 'roles.view', 'personnel.leaves.use', 'personnel.leaves.review', 'personnel.reports.use', 'personnel.reports.review', 'personnel.payment-requests.use', 'personnel.payment-requests.review'];
    $personnelVisible = $correspondenceVisible || collect($personnelPermissions)->contains(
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
@endphp

<svg class="sidebar-symbols" aria-hidden="true">
    <symbol id="sidebar-icon-dashboard" viewBox="0 0 24 24">
        <path d="M4 13a8 8 0 1116 0M12 13l4-4M5 19h14" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
    </symbol>
    <symbol id="sidebar-icon-products" viewBox="0 0 24 24">
        <path d="M4 7l8-4 8 4-8 4-8-4zm0 0v10l8 4 8-4V7M12 11v10" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/>
    </symbol>
    <symbol id="sidebar-icon-warehouse" viewBox="0 0 24 24">
        <path d="M3 10l9-6 9 6v10H3V10zm4 10v-7h10v7M8 13h8M8 16h8" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
    </symbol>
    <symbol id="sidebar-icon-sales" viewBox="0 0 24 24">
        <path d="M3 4h2l2.2 10.2a2 2 0 002 1.6h7.7a2 2 0 001.9-1.4L20 8H7M10 20h.01M17 20h.01M10 11l1.5 1.5L15 9" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
    </symbol>
    <symbol id="sidebar-icon-finance" viewBox="0 0 24 24">
        <path d="M4 6.5A2.5 2.5 0 016.5 4H18a2 2 0 012 2v12a2 2 0 01-2 2H6a2 2 0 01-2-2V6.5zm0 1.5h14a2 2 0 012 2v4h-5a2 2 0 110-4h5M15 12h.01" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
    </symbol>
    <symbol id="sidebar-icon-config" viewBox="0 0 24 24">
        <path d="M12 8.5a3.5 3.5 0 110 7 3.5 3.5 0 010-7zm0-5v2m0 13v2M3.5 12h2m13 0h2M6 6l1.4 1.4M16.6 16.6L18 18M18 6l-1.4 1.4M7.4 16.6L6 18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
    </symbol>
</svg>

<div class="sidebar-backdrop" id="sidebarBackdrop"></div>

<aside class="app-sidebar"
       id="appSidebar"
       data-initial-open-section="{{ $initialOpenSection }}"
       aria-label="منوی اصلی">
    <div class="sidebar-scroll">
        <div class="app-sidebar__mobile-head">
            <img class="app-sidebar__logo" src="{{ asset('logo.png') }}" alt="{{ config('app.name') }}">
            <div class="app-sidebar__mobile-copy">
                <span class="app-sidebar__title">{{ config('app.name', 'نرم افزار داخلی آریا گستر') }}</span>
                <span class="app-sidebar__subtitle">مدیریت موجودی و گردش کالا</span>
            </div>
            <button type="button" class="sidebar-close-btn" id="sidebarCloseBtn" aria-label="بستن منو">
                <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                    <path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                </svg>
            </button>
        </div>

        <div class="app-sidebar__brand">
            <img class="app-sidebar__logo" src="{{ asset('logo.png') }}" alt="{{ config('app.name') }}">
            <div class="app-sidebar__brand-copy">
                <span class="app-sidebar__title">{{ config('app.name', 'نرم افزار داخلی آریا گستر') }}</span>
                <span class="app-sidebar__subtitle">مدیریت موجودی و گردش کالا</span>
            </div>
        </div>

        @canPermission('dashboard.view')
            <a class="sidebar-section-title sidebar-section-link {{ $isRoute('dashboard') ? 'is-active' : '' }}"
               href="{{ route('dashboard') }}"
               title="داشبورد">
                <span class="sidebar-section-main">
                    <svg class="sidebar-icon" aria-hidden="true"><use href="#sidebar-icon-dashboard"/></svg>
                    <span class="sidebar-label">داشبورد</span>
                </span>
            </a>
        @endcanPermission

        @canAnyPermission(['products.view','products.create','stock_in.view','products.price_changes.view','products.export','products.change_status'])
            <div class="sidebar-accordion-item {{ $productsActive ? 'is-open' : '' }}" data-accordion-section="products">
                <button type="button"
                        class="sidebar-section-title sidebar-accordion-trigger {{ $productsActive ? 'is-active' : '' }}"
                        data-accordion-trigger
                        aria-expanded="{{ $productsActive ? 'true' : 'false' }}"
                        title="کالاهای آریا">
                    <span class="sidebar-section-main">
                        <svg class="sidebar-icon" aria-hidden="true"><use href="#sidebar-icon-products"/></svg>
                        <span class="sidebar-label">کالاهای آریا</span>
                    </span>
                    <svg class="sidebar-accordion-trigger-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <path d="M6 9l6 6 6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </button>
                <div class="sidebar-accordion-panel" data-accordion-panel>
                    <div class="sidebar-submenu">
                        @canPermission('products.view')
                            <a class="sidebar-sublink {{ $is('products.index') }}" href="{{ route('products.index') }}">نمایش کالاها</a>
                        @endcanPermission
                        @canPermission('products.create')
                            <a class="sidebar-sublink {{ $is('products.create') }}" href="{{ route('products.create') }}">تعریف کالا</a>
                        @endcanPermission
                        @canPermission('stock_in.view')
                            <a class="sidebar-sublink {{ $is('purchases.*') }}" href="{{ route('purchases.index') }}">خرید کالا</a>
                        @endcanPermission

                        @canPermission('products.price_changes.view')
                            <a class="sidebar-sublink {{ $is('products.price-changes.*') ?: $pathActive('products/price-changes', 'products/price-changes/*') }}" href="{{ route('products.price-changes.index') }}">تغییر قیمت کالا</a>
                        @endcanPermission
                        @canPermission('products.export')
                            <a class="sidebar-sublink {{ $is('admin.product-exports.*') }}" href="{{ route('admin.product-exports.index') }}">خروجی کالا</a>
                        @endcanPermission
                        @canPermission('products.change_status')
                            <a class="sidebar-sublink {{ $is('product-deactivation-documents.*') }}" href="{{ route('product-deactivation-documents.index') }}">مدیریت وضعیت فروش</a>
                        @endcanPermission
                    </div>
                </div>
            </div>
        @endcanAnyPermission

        @canAnyPermission(['page.warehouse.sales_limits','page.warehouse.daily_sales','issues.view','warehouse.collection.queue.view','warehouse.shipping.queue.view','warehouse_reservations.view','page.warehouse.inbound_queue','inventory.count.view','assets.view','warehouse_map.view'])
            <div class="sidebar-accordion-item {{ $warehouseActive ? 'is-open' : '' }}" data-accordion-section="warehouse">
                <button type="button"
                        class="sidebar-section-title sidebar-accordion-trigger {{ $warehouseActive ? 'is-active' : '' }}"
                        data-accordion-trigger
                        aria-expanded="{{ $warehouseActive ? 'true' : 'false' }}"
                        title="{{ config('app.warehouse_section_name', 'انبارداری شرکت آریا') }}">
                    <span class="sidebar-section-main">
                        <svg class="sidebar-icon" aria-hidden="true"><use href="#sidebar-icon-warehouse"/></svg>
                        <span class="sidebar-label">{{ config('app.warehouse_section_name', 'انبارداری شرکت آریا') }}</span>
                    </span>
                    <svg class="sidebar-accordion-trigger-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <path d="M6 9l6 6 6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </button>
                <div class="sidebar-accordion-panel" data-accordion-panel>
                    <div class="sidebar-submenu">
                        @canPermission('issues.view')
                            <a class="sidebar-sublink {{ $isRoute('vouchers.sales.queue', 'vouchers.sales.queue.*') || $isPath('vouchers/sales/queue', 'vouchers/sales/queue/*') ? '' : ($is('vouchers.*') ?: $pathActive('vouchers', 'vouchers/*')) }}" href="{{ route('vouchers.index') }}">حواله‌های انبار</a>
                        @endcanPermission
                        @canPermission('warehouse.collection.queue.view')
                            <a class="sidebar-sublink {{ $is('vouchers.sales.queue', 'vouchers.sales.queue.*') ?: $pathActive('vouchers/sales/queue', 'vouchers/sales/queue/*') }}" href="{{ route('vouchers.sales.queue') }}">صف جمع‌آوری فاکتور</a>
                        @endcanPermission
                        @canPermission('page.warehouse.inbound_queue')
                            <a class="sidebar-sublink {{ $is('warehouse.inbound.*') ?: $pathActive('warehouse/inbound-queue', 'warehouse/inbound-queue/*') }}" href="{{ route('warehouse.inbound.index') }}">صف ورودی موجودی</a>
                        @endcanPermission
                        @canPermission('warehouse.shipping.queue.view')
                            <a class="sidebar-sublink {{ $is('warehouse.shipping.*') ?: $pathActive('warehouse/shipping', 'warehouse/shipping/*') }}" href="{{ route('warehouse.shipping.index') }}">صف ارسال فاکتور</a>
                        @endcanPermission
                        @canPermission('warehouse_reservations.view')
                            <a class="sidebar-sublink {{ $is('warehouse-reservations.*') ?: $pathActive('warehouse-reservations', 'warehouse-reservations/*') }}" href="{{ route('warehouse-reservations.index') }}">مدیریت رزرو موجودی</a>
                        @endcanPermission
                        @canPermission('page.warehouse.sales_limits')
                            <a class="sidebar-sublink {{ $is('warehouse.sales-limits.*') }}" href="{{ route('warehouse.sales-limits.index') }}">سهمیه و حدود فروش کالا</a>
                        @endcanPermission
                        @canPermission('page.warehouse.daily_sales')
                            <a class="sidebar-sublink {{ $is('warehouse.daily-sales.*') }}" href="{{ route('warehouse.daily-sales.index') }}">گزارش فروش روز</a>
                        @endcanPermission
                        @canPermission('assets.view')
                            <a class="sidebar-sublink {{ $is('asset.*') ?: $pathActive('warehouse/asset-trustee', 'warehouse/asset-trustee/*') }}" href="{{ route('asset.hub') }}">امین اموال</a>
                        @endcanPermission
                        @canPermission('inventory.count.view')
                            <a class="sidebar-sublink {{ $is('stocktake.*', 'stocktake.index') ?: $pathActive('stocktake', 'stocktake/*') }}" href="{{ route('stocktake.index') }}">انبارگردانی</a>
                        @endcanPermission
                    </div>
                </div>
            </div>
        @endcanAnyPermission

        @canAnyPermission(['preinvoices.create','preinvoices.own.view','customers.view','page.sales.returns','page.commercial.invoice_reassignments','commercial.customers.transfer','commercial.satisfaction.manage','commercial.sales_activity.view'])
            <div class="sidebar-accordion-item {{ $salesActive ? 'is-open' : '' }}" data-accordion-section="sales">
                <button type="button"
                        class="sidebar-section-title sidebar-accordion-trigger {{ $salesActive ? 'is-active' : '' }}"
                        data-accordion-trigger
                        aria-expanded="{{ $salesActive ? 'true' : 'false' }}"
                        title="بازرگانی و فروش">
                    <span class="sidebar-section-main">
                        <svg class="sidebar-icon" aria-hidden="true"><use href="#sidebar-icon-sales"/></svg>
                        <span class="sidebar-label">بازرگانی و فروش</span>
                    </span>
                    <svg class="sidebar-accordion-trigger-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <path d="M6 9l6 6 6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </button>
                <div class="sidebar-accordion-panel" data-accordion-panel>
                    <div class="sidebar-submenu">
                        @canPermission('preinvoices.create')
                            <a class="sidebar-sublink {{ $is('preinvoice.create') }}" href="{{ route('preinvoice.create') }}">ثبت پیش‌فاکتور</a>
                        @endcanPermission
                        @canPermission('preinvoices.own.view')
                            <a class="sidebar-sublink {{ $is('preinvoice.my.*') }}" href="{{ route('preinvoice.my.index') }}">فاکتورها و پیش‌فاکتورهای من</a>
                        @endcanPermission
                        @canAnyPermission(['preinvoices.create','preinvoices.own.view','commercial.customers.transfer'])
                            <a class="sidebar-sublink {{ $is('commercial.customers.index') }}" href="{{ route('commercial.customers.index') }}">مشتریان من</a>
                            <a class="sidebar-sublink {{ $is('commercial.followups.*', 'commercial.sales-activity.personal') }}" href="{{ route('commercial.sales-activity.personal') }}">پیگیری‌های من و تقویم</a>
                        @endcanAnyPermission
                        @canPermission('commercial.sales_activity.view')
                            <a class="sidebar-sublink {{ $is('commercial.sales-activity.index') }}" href="{{ route('commercial.sales-activity.index') }}">مدیریت فعالیت فروش</a>
                        @endcanPermission
                        @canPermission('commercial.satisfaction.manage')
                            <a class="sidebar-sublink {{ $is('commercial.satisfaction.*') }}" href="{{ route('commercial.satisfaction.index') }}">ثبت رضایت مشتریان</a>
                        @endcanPermission
                        @canPermission('customers.view')
                            <a class="sidebar-sublink {{ $is('persons.*') }}" href="{{ route('persons.index') }}">اشخاص و طرف‌حساب‌ها</a>
                        @endcanPermission
                        @canAnyPermission(['page.commercial.invoice_reassignments','commercial.customers.transfer'])
                            <a class="sidebar-sublink {{ $is('commercial.transfers.*', 'commercial.invoice-reassignments.*', 'commercial.customers.transfers') }}" href="{{ route('commercial.transfers.index') }}">اسناد انتقال مشتری و فاکتور</a>
                        @endcanAnyPermission
                    </div>
                </div>
            </div>
        @endcanAnyPermission

        @canAnyPermission(['preinvoices.finance.view','account_statements.view','invoices.view','cheques.view','finance.reports.view'])
            <div class="sidebar-accordion-item {{ $financeActive ? 'is-open' : '' }}" data-accordion-section="finance">
                <button type="button"
                        class="sidebar-section-title sidebar-accordion-trigger {{ $financeActive ? 'is-active' : '' }}"
                        data-accordion-trigger
                        aria-expanded="{{ $financeActive ? 'true' : 'false' }}"
                        title="مالی">
                    <span class="sidebar-section-main">
                        <svg class="sidebar-icon" aria-hidden="true"><use href="#sidebar-icon-finance"/></svg>
                        <span class="sidebar-label">مالی</span>
                    </span>
                    <svg class="sidebar-accordion-trigger-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <path d="M6 9l6 6 6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </button>
                <div class="sidebar-accordion-panel" data-accordion-panel>
                    <div class="sidebar-submenu">
                        @canPermission('preinvoices.finance.view')
                            <a class="sidebar-sublink {{ $is('preinvoice.draft.*') }}" href="{{ route('preinvoice.draft.index') }}">در انتظار تایید مالی</a>
                        @endcanPermission
                        @canPermission('account_statements.view')
                            <a class="sidebar-sublink {{ $is('account-statements.*') }}" href="{{ route('account-statements.index') }}">گردش حساب اشخاص</a>
                        @endcanPermission
                        @canPermission('invoices.view')
                            <a class="sidebar-sublink {{ $is('invoices.*') }}" href="{{ route('invoices.index') }}">فاکتورها</a>
                        @endcanPermission
                        @canPermission('finance.reports.view')
                            <a class="sidebar-sublink {{ $financeReportsActive ? 'active' : '' }}" href="{{ route('finance.reports.index') }}">گزارش مالی</a>
                            <a class="sidebar-sublink {{ $financeOperationsActive ? 'active' : '' }}" href="{{ route('finance.operations.index') }}">عملیات مالی</a>
                        @endcanPermission
                    </div>
                </div>
            </div>
        @endcanAnyPermission

        @if($personnelVisible)
            <div class="sidebar-accordion-item {{ $personnelActive ? 'is-open' : '' }}" data-accordion-section="personnel">
                <button type="button" class="sidebar-section-title sidebar-accordion-trigger {{ $personnelActive ? 'is-active' : '' }}" data-accordion-trigger aria-expanded="{{ $personnelActive ? 'true' : 'false' }}" title="پرسنل و همکاری">
                    <span class="sidebar-section-main"><span class="sidebar-personnel-icon"><svg class="sidebar-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2m20 0v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0Z" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>@if($correspondenceVisible)<span class="sidebar-correspondence-badge sidebar-correspondence-badge--parent" data-correspondence-badge data-count="{{ $correspondenceCount }}" title="{{ $correspondenceCountText }} مورد نیازمند مشاهده" aria-label="{{ $correspondenceCountText }} مورد نیازمند مشاهده" @if(!$correspondenceCount) hidden @endif>{{ $correspondenceBadgeText }}</span>@endif</span><span class="sidebar-label">پرسنل و همکاری</span></span>
                    <svg class="sidebar-accordion-trigger-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M6 9l6 6 6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                </button>
                <div class="sidebar-accordion-panel" data-accordion-panel><div class="sidebar-submenu">
                    @canAnyPermission(['users.view','permissions.view','roles.view'])<a class="sidebar-sublink {{ $is('users.*','admin.permissions.*','admin.roles.*','admin.personnel.*') }}" href="{{ route('users.index') }}">مدیریت پرسنل و چارت سازمانی</a>@endcanAnyPermission
                    @canAnyPermission(['personnel.leaves.use','personnel.leaves.review'])
                        <a class="sidebar-sublink sidebar-leave-link {{ $is('personnel.leaves.*') }}"
                           href="{{ route('personnel.leaves.index', $pendingLeaveCount ? ['tab' => 'team'] : []) }}">
                            <span class="sidebar-leave-icon">
                                <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                    <rect x="3" y="5" width="18" height="16" rx="2" stroke="currentColor" stroke-width="1.7"/>
                                    <path d="M8 3v4M16 3v4M3 10h18M8 15l2.2 2.2L16 12.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
                                </svg>
                                <span class="sidebar-leave-badge" data-personnel-leave-badge data-count="{{ $pendingLeaveCount }}" role="status" aria-live="polite" aria-atomic="true"
                                      title="{{ $pendingLeaveCountText }} درخواست مرخصی نیازمند اقدام"
                                      aria-label="{{ $pendingLeaveCountText }} درخواست مرخصی نیازمند اقدام"
                                      @if(!$pendingLeaveCount) hidden @endif>{{ $pendingLeaveBadgeText }}</span>
                            </span>
                            <span class="sidebar-leave-label">مرخصی‌های پرسنل</span>
                        </a>
                    @endcanAnyPermission
                    
                    @canAnyPermission(['personnel.reports.use','personnel.reports.review'])<a class="sidebar-sublink {{ $is('personnel.reports.*') }}" href="{{ route('personnel.reports.index') }}">گزارش‌های کار</a>@endcanAnyPermission
                    @if($correspondenceVisible)
                        <div class="sidebar-correspondence-row">
                            <a class="sidebar-sublink sidebar-correspondence-link {{ $is('correspondence.*','personnel.payments.*','personnel.advances.*','personnel.expenses.*') }}" href="{{ route('correspondence.index') }}">مکاتبات اداری</a>
                            <a class="sidebar-correspondence-badge sidebar-correspondence-badge--child" data-correspondence-badge data-count="{{ $correspondenceCount }}" href="{{ route('correspondence.index', ['box'=>'search','attention'=>1]) }}" title="{{ $correspondenceCountText }} مورد نیازمند مشاهده" aria-label="{{ $correspondenceCountText }} مورد نیازمند مشاهده" @if(!$correspondenceCount) hidden @endif>{{ $correspondenceBadgeText }}</a>
                        </div>
                    @endif
                </div></div>
            </div>
        @endif

        @canAnyPermission(['categories.view','model_lists.view','shipping_methods.view','logs.view','inventory_webhooks.view','settings.edit','page.settings.cny_pricing'])
            <div class="sidebar-accordion-item {{ $configActive ? 'is-open' : '' }}" data-accordion-section="config">
                <button type="button"
                        class="sidebar-section-title sidebar-accordion-trigger {{ $configActive ? 'is-active' : '' }}"
                        data-accordion-trigger
                        aria-expanded="{{ $configActive ? 'true' : 'false' }}"
                        title="پیکربندی">
                    <span class="sidebar-section-main">
                        <svg class="sidebar-icon" aria-hidden="true"><use href="#sidebar-icon-config"/></svg>
                        <span class="sidebar-label">پیکربندی</span>
                    </span>
                    <svg class="sidebar-accordion-trigger-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <path d="M6 9l6 6 6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </button>
                <div class="sidebar-accordion-panel" data-accordion-panel>
                    <div class="sidebar-submenu">
                        @canPermission('categories.view')
                            <a class="sidebar-sublink {{ $is('categories.*') }}" href="{{ route('categories.index') }}">دسته‌بندی کالاها</a>
                        @endcanPermission
                        @canPermission('model_lists.view')
                            <a class="sidebar-sublink {{ $is('model-lists.*') }}" href="{{ route('model-lists.index') }}">مدل لیست کالا</a>
                        @endcanPermission
                        @canPermission('shipping_methods.view')
                            <a class="sidebar-sublink {{ $is('shipping-methods.*') }}" href="{{ route('shipping-methods.index') }}">روش‌های ارسال بار</a>
                        @endcanPermission
                        @canPermission('logs.view')
                            <a class="sidebar-sublink {{ $is('activity-logs.*') }}" href="{{ route('activity-logs.index') }}">لاگ فعالیت کاربران</a>
                        @endcanPermission
                        @canPermission('inventory_webhooks.view')
                            <a class="sidebar-sublink {{ $is('inventory-webhooks.*') }}" href="{{ route('inventory-webhooks.index') }}">مدیریت API موجودی/قیمت</a>
                        @endcanPermission
                        @if(\Illuminate\Support\Facades\Route::has('admin.cny-pricing.index'))
                            @canPermission('page.settings.cny_pricing')
                                <a class="sidebar-sublink {{ $is('admin.cny-pricing.*') }}" href="{{ route('admin.cny-pricing.index') }}">قیمت‌گذاری یوآنی</a>
                            @endcanPermission
                        @endif
                        @canPermission('settings.edit')
                            <a class="sidebar-sublink {{ $is('admin.invoice-payment-settings.*') }}" href="{{ route('admin.invoice-payment-settings.edit') }}">اطلاعات واریز فاکتور مشتری</a>
                        @endcanPermission
                    </div>
                </div>
            </div>
        @endcanAnyPermission
    </div>
</aside>
