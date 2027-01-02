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

    $reviewingReceipts = $isRoute('sales-workflow.show') && request()->route('order')?->sales_stage === 'finance';
    $reviewingTerms = $isRoute('sales-workflow.*') && ! $reviewingReceipts;
    $salesActive = $reviewingTerms || $isSalesReturnRoute || $isRoute('sales-returns.*', 'preinvoice.create', 'preinvoice.my.*', 'persons.*', 'commercial.invoice-reassignments.*', 'commercial.customers.*', 'commercial.transfers.*', 'commercial.followups.*', 'commercial.sales-activity.*', 'commercial.special-sales.*', 'commercial.satisfaction.*');
    $financeOperationsActive = $isRoute('finance.operations.*', 'finance.reports.payment-calculator.*', 'finance.saeidian-cheques.*');
    $financeReportsActive = $isRoute('finance.reports.*') && ! $financeOperationsActive;
    $overviewVisible = auth()->check() && \App\Support\PageAccessCatalog::userCanRoute(auth()->user(), 'finance.oversight.index');
    $financeActive = $reviewingReceipts || $financeOperationsActive || $financeReportsActive || $isRoute('preinvoice.draft.*', 'account-statements.*', 'invoices.*', 'finance.cheques.*', 'finance.oversight.*');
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
    $quotaPendingText = \App\Support\SalesActivityFormat::number($quotaPendingCount);
    $quotaPendingBadge = $quotaPendingCount > 99 ? '۹۹+' : $quotaPendingText;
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
@endphp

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
                    <svg class="sidebar-icon" aria-hidden="true" focusable="false"><use href="#sidebar-icon-dashboard"/></svg>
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
                        title="{{ config('learning.sidebar_sections.products') }}">
                    <span class="sidebar-section-main">
                        <svg class="sidebar-icon" aria-hidden="true" focusable="false"><use href="#sidebar-icon-products"/></svg>
                        <span class="sidebar-label">{{ config('learning.sidebar_sections.products') }}</span>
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
                        title="{{ config('learning.sidebar_sections.warehouse') }}">
                    <span class="sidebar-section-main">
                        <svg class="sidebar-icon" aria-hidden="true" focusable="false"><use href="#sidebar-icon-warehouse"/></svg>
                        <span class="sidebar-label">{{ config('learning.sidebar_sections.warehouse') }}</span>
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
                            <a class="sidebar-sublink {{ $is('vouchers.sales.queue', 'vouchers.sales.queue.*') ?: $pathActive('vouchers/sales/queue', 'vouchers/sales/queue/*') }}" href="{{ route('vouchers.sales.queue') }}">صف جمع‌آوری فاکتور
                                @isset($salesQueueCounts['collection'])
                                    <span class="badge rounded-pill bg-primary ms-auto" data-sales-queue="collection">{{ \App\Support\SalesActivityFormat::number($salesQueueCounts['collection']) }}</span>
                                @endisset
                            </a>
                        @endcanPermission
                        @canPermission('page.warehouse.inbound_queue')
                            <a class="sidebar-sublink {{ $is('warehouse.inbound.*') ?: $pathActive('warehouse/inbound-queue', 'warehouse/inbound-queue/*') }}" href="{{ route('warehouse.inbound.index') }}">صف ورودی موجودی</a>
                        @endcanPermission
                        @canPermission('warehouse.shipping.queue.view')
                            <a class="sidebar-sublink {{ $is('warehouse.shipping.*') ?: $pathActive('warehouse/shipping', 'warehouse/shipping/*') }}" href="{{ route('warehouse.shipping.index') }}">صف ارسال فاکتور
                                @isset($salesQueueCounts['shipping'])
                                    <span class="badge rounded-pill bg-primary ms-auto" data-sales-queue="shipping">{{ \App\Support\SalesActivityFormat::number($salesQueueCounts['shipping']) }}</span>
                                @endisset
                            </a>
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

        @canAnyPermission(['preinvoices.create','preinvoices.own.view','page.sales.manager_review','customers.view','page.sales.returns','page.commercial.invoice_reassignments','commercial.customers.transfer','commercial.satisfaction.manage','commercial.sales_activity.view'])
            <div class="sidebar-accordion-item {{ $salesActive ? 'is-open' : '' }}" data-accordion-section="sales">
                <button type="button"
                        class="sidebar-section-title sidebar-accordion-trigger {{ $salesActive ? 'is-active' : '' }}"
                        data-accordion-trigger
                        aria-expanded="{{ $salesActive ? 'true' : 'false' }}"
                        title="{{ config('learning.sidebar_sections.sales') }}">
                    <span class="sidebar-section-main">
                        <svg class="sidebar-icon" aria-hidden="true" focusable="false"><use href="#sidebar-icon-sales"/></svg>
                        <span class="sidebar-label">{{ config('learning.sidebar_sections.sales') }}</span>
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
                        @if(\App\Support\SalesWorkflow::enabled())
                            @canPermission('page.sales.manager_review')
                                <a class="sidebar-sublink {{ $reviewingTerms ? 'active' : '' }}" href="{{ route('sales-workflow.index') }}">صف مدیر فروش
                                    @isset($salesQueueCounts['manager'])
                                        <span class="badge rounded-pill bg-primary ms-auto" data-sales-queue="manager">{{ \App\Support\SalesActivityFormat::number($salesQueueCounts['manager']) }}</span>
                                    @endisset
                                </a>
                            @endcanPermission
                        @endif
                        @canPermission('preinvoices.own.view')
                            <a class="sidebar-sublink {{ $is('preinvoice.my.*') }}" href="{{ route('preinvoice.my.index') }}">فاکتورها و پیش‌فاکتورهای من</a>
                        @endcanPermission
                        @canAnyPermission(['preinvoices.create','preinvoices.own.view','commercial.customers.transfer'])
                            <a class="sidebar-sublink {{ $is('commercial.customers.index') }}" href="{{ route('commercial.customers.index') }}">مشتریان من</a>
                            <a class="sidebar-sublink {{ $is('commercial.followups.*', 'commercial.sales-activity.personal') }}" href="{{ route('commercial.sales-activity.personal') }}">پیگیری‌های من و تقویم</a>
                        @endcanAnyPermission
                        @if(\App\Support\PermissionCatalog::userHasPermission(auth()->user(), 'commercial.sales_activity.view'))
                            <a class="sidebar-sublink {{ $is('commercial.sales-activity.index') }}" href="{{ route('commercial.sales-activity.index') }}">
                                مدیریت فعالیت فروش
                            </a>
                        @endif
                        @if($specialSalesVisible)
                            <a class="sidebar-sublink {{ $is('commercial.special-sales.*') }}" href="{{ route('commercial.special-sales.index') }}">
                                فروش ویژه و سهمیه
                                <span class="sidebar-correspondence-badge sidebar-correspondence-badge--child" data-sales-quota-badge data-sales-quota-pending-count
                                      data-endpoint="{{ route('commercial.sales-activity.quota-requests.pending-count') }}"
                                      aria-label="{{ $quotaPendingText }} درخواست منتظر اقدام" title="{{ $quotaPendingText }} درخواست منتظر اقدام"
                                      @if($quotaPendingCount === 0) hidden @endif>{{ $quotaPendingBadge }}</span>
                            </a>
                        @endif
                        @canPermission('commercial.satisfaction.manage')
                            <a class="sidebar-sublink {{ $is('commercial.satisfaction.*') }}" href="{{ route('commercial.satisfaction.index') }}" title="ثبت رضایت مشتریان و پیگیری خرید">تماس و پیگیری مشتریان</a>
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

        @if($overviewVisible || \Illuminate\Support\Facades\Blade::check('canAnyPermission', ['preinvoices.finance.view','account_statements.view','invoices.view','cheques.view','finance.reports.view']))
            @php
                $chequeReminders = app(\App\Services\ChequeFollowUpSummary::class)->sidebar(auth()->user());
            @endphp
            <div class="sidebar-accordion-item {{ $financeActive ? 'is-open' : '' }}" data-accordion-section="finance">
                <button type="button"
                        class="sidebar-section-title sidebar-accordion-trigger {{ $financeActive ? 'is-active' : '' }}"
                        data-accordion-trigger
                        aria-expanded="{{ $financeActive ? 'true' : 'false' }}"
                        title="{{ config('learning.sidebar_sections.finance') }}">
                    <span class="sidebar-section-main">
                        <span class="sidebar-finance-icon">
                            <svg class="sidebar-icon" aria-hidden="true" focusable="false"><use href="#sidebar-icon-finance"/></svg>
                            @if($chequeReminders)
                                <span class="sidebar-cheque-badge" title="{{ \App\Support\SalesActivityFormat::number($chequeReminders['count']) }} چک نیازمند پیگیری"
                                      aria-label="{{ \App\Support\SalesActivityFormat::number($chequeReminders['count']) }} چک نیازمند پیگیری">{{ $chequeReminders['count'] > 99 ? '۹۹+' : \App\Support\SalesActivityFormat::number($chequeReminders['count']) }}</span>
                            @endif
                        </span>
                        <span class="sidebar-label">{{ config('learning.sidebar_sections.finance') }}</span>
                    </span>
                    <svg class="sidebar-accordion-trigger-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <path d="M6 9l6 6 6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </button>
                <div class="sidebar-accordion-panel" data-accordion-panel>
                    <div class="sidebar-submenu">
                        @canPermission('preinvoices.finance.view')
                            <a class="sidebar-sublink {{ $reviewingReceipts ? 'active' : $is('preinvoice.draft.*') }}" href="{{ route('preinvoice.draft.index') }}">در انتظار تایید مالی
                                @isset($salesQueueCounts['finance'])
                                    <span class="badge rounded-pill bg-primary ms-auto" data-sales-queue="finance">{{ \App\Support\SalesActivityFormat::number($salesQueueCounts['finance']) }}</span>
                                @endisset
                            </a>
                        @endcanPermission
                        @canPermission('account_statements.view')
                            <a class="sidebar-sublink {{ $is('account-statements.*') }}" href="{{ route('account-statements.index') }}">گردش حساب اشخاص</a>
                        @endcanPermission
                        @canPermission('invoices.view')
                            <a class="sidebar-sublink {{ $is('invoices.*') }}" href="{{ route('invoices.index') }}">فاکتورها</a>
                        @endcanPermission
                        @canPermission('cheques.view')
                            <a class="sidebar-sublink {{ $is('finance.cheques.*') }}" href="{{ route('finance.cheques.index') }}">چک‌های دریافتی</a>
                            @if($chequeReminders)
                                <div class="sidebar-cheque-reminders" data-cheque-reminders role="group" aria-label="چک‌های نیازمند پیگیری">
                                    @foreach($chequeReminders['groups'] as $group => $bucket)
                                        @continue(!$bucket['count'])
                                        @php
                                            $target = $group === 'unallocated' ? ['link' => $group] : ['due' => $group];
                                            $caption = $group === 'unallocated' ? 'بدون ارجاع' : \App\Services\ReceivedChequeRegister::DUE[$group];
                                            $hint = $caption.' · '.\App\Support\SalesActivityFormat::number($bucket['count']).' چک · '.\App\Support\SalesActivityFormat::number($bucket['amount']).' ریال';
                                        @endphp
                                        <a href="{{ route('finance.cheques.index', $target) }}" data-group="{{ $group }}" title="{{ $hint }}" aria-label="{{ $hint }}">
                                            <span>{{ $caption }}</span><b>{{ \App\Support\SalesActivityFormat::number($bucket['count']) }}</b>
                                        </a>
                                    @endforeach
                                </div>
                            @endif
                        @endcanPermission
                        @canPermission('finance.reports.view')
                            <a class="sidebar-sublink {{ $financeReportsActive ? 'active' : '' }}" href="{{ route('finance.reports.index') }}">گزارش مالی</a>
                            <a class="sidebar-sublink {{ $financeOperationsActive ? 'active' : '' }}" href="{{ route('finance.operations.index') }}">عملیات مالی</a>
                        @endcanPermission
                        @if($overviewVisible)
                            <a class="sidebar-sublink {{ $is('finance.oversight.*') }}" href="{{ route('finance.oversight.index') }}">نظارت بر عملیات</a>
                        @endif
                    </div>
                </div>
            </div>
        @endif

        @if($personnelVisible)
            <div class="sidebar-accordion-item {{ $personnelActive ? 'is-open' : '' }}" data-accordion-section="personnel">
                <button type="button" class="sidebar-section-title sidebar-accordion-trigger {{ $personnelActive ? 'is-active' : '' }}" data-accordion-trigger aria-expanded="{{ $personnelActive ? 'true' : 'false' }}" title="{{ config('learning.sidebar_sections.personnel') }}">
                    <span class="sidebar-section-main"><span class="sidebar-personnel-icon"><svg class="sidebar-icon" aria-hidden="true" focusable="false"><use href="#sidebar-icon-personnel"/></svg><span class="sidebar-correspondence-badge sidebar-personnel-total-badge" data-personnel-total-badge data-count="{{ $personnelAttentionCount }}" title="{{ $personnelAttentionCountText }} مورد نیازمند مشاهده در پرسنل و همکاری" aria-label="{{ $personnelAttentionCountText }} مورد نیازمند مشاهده در پرسنل و همکاری" @if(!$personnelAttentionCount) hidden @endif>{{ $personnelAttentionBadgeText }}</span></span><span class="sidebar-label">{{ config('learning.sidebar_sections.personnel') }}</span></span>
                    <svg class="sidebar-accordion-trigger-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M6 9l6 6 6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>
                </button>
                <div class="sidebar-accordion-panel" data-accordion-panel><div class="sidebar-submenu">
                    @if($learningMenuVisible)
                        <a class="sidebar-sublink {{ $is('learning.index', 'learning.course', 'learning.lesson', 'learning.preferences.*') }}" href="{{ route('learning.index') }}">
                            آموزش سامانه
                        </a>
                        @if($correspondenceUser->isAdministrator())
                            <a class="sidebar-sublink {{ $is('learning.admin.*') }}" href="{{ route('learning.admin.index') }}">مدیریت آموزش</a>
                        @endif
                    @endif
                    @canAnyPermission(['users.view','permissions.view','roles.view'])<a class="sidebar-sublink {{ $is('users.*','admin.permissions.*','admin.roles.*','admin.personnel.*') }}" href="{{ route('users.index') }}">مدیریت پرسنل و چارت سازمانی</a>@endcanAnyPermission
                    @canAnyPermission(['personnel.leaves.use','personnel.leaves.review'])
                        <a class="sidebar-sublink sidebar-leave-link {{ $is('personnel.leaves.*') }}"
                           href="{{ route('personnel.leaves.index', $unseenLeaveCount ? ['tab' => 'team'] : []) }}">
                            <span class="sidebar-leave-label">مرخصی‌های پرسنل</span>
                            <span class="sidebar-leave-badge" data-personnel-leave-badge data-count="{{ $unseenLeaveCount }}" role="status" aria-live="polite" aria-atomic="true"
                                  title="{{ $unseenLeaveCountText }} درخواست مرخصی مشاهده‌نشده"
                                  aria-label="{{ $unseenLeaveCountText }} درخواست مرخصی مشاهده‌نشده"
                                  @if(!$unseenLeaveCount) hidden @endif>{{ $unseenLeaveBadgeText }}</span>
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

        @php($canEditInvoiceBank = auth()->user()->hasPermission('settings.edit') && \App\Support\PageAccessCatalog::userCanRoute(auth()->user(), 'admin.invoice-payment-settings.edit'))
        @if($showDiamond || $canEditInvoiceBank || \Illuminate\Support\Facades\Blade::check('canAnyPermission', ['categories.view','model_lists.view','shipping_methods.view','logs.view','inventory_webhooks.view','page.settings.cny_pricing']))
            <div class="sidebar-accordion-item {{ $configActive ? 'is-open' : '' }}" data-accordion-section="config">
                <button type="button"
                        class="sidebar-section-title sidebar-accordion-trigger {{ $configActive ? 'is-active' : '' }}"
                        data-accordion-trigger
                        aria-expanded="{{ $configActive ? 'true' : 'false' }}"
                        title="{{ config('learning.sidebar_sections.config') }}">
                    <span class="sidebar-section-main">
                        <svg class="sidebar-icon" aria-hidden="true" focusable="false"><use href="#sidebar-icon-config"/></svg>
                        <span class="sidebar-label">{{ config('learning.sidebar_sections.config') }}</span>
                    </span>
                    <svg class="sidebar-accordion-trigger-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <path d="M6 9l6 6 6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </button>
                <div class="sidebar-accordion-panel" data-accordion-panel>
                    <div class="sidebar-submenu">
                        @if($showDiamond)
                            <a class="sidebar-sublink {{ $diamondActive ? 'active' : '' }}" href="{{ route('sales-credit.index') }}">مشتریان دایموند</a>
                        @endif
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
                        @if($canEditInvoiceBank)
                            <a class="sidebar-sublink {{ $is('admin.invoice-payment-settings.*') }}" href="{{ route('admin.invoice-payment-settings.edit') }}">اطلاعات واریز فاکتور مشتری</a>
                        @endif
                    </div>
                </div>
            </div>
        @endif
    </div>
</aside>
