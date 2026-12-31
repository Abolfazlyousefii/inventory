
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?php echo e(csrf_token()); ?>">
    <link rel="icon" type="image/x-icon" href="<?php echo e(asset('favicon.ico')); ?>?v=arya-circle">
    <?php echo $__env->make('layouts.page-loading', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?>
    <script src="<?php echo e(asset('js/app-theme.js')); ?>?v=20261025d"></script>
    <script src="<?php echo e(asset('js/rial-inputs.js')); ?>?v=20261214a"></script>

    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(session('preinvoice_submit_succeeded')): ?>
        <script>
            try {
                localStorage.removeItem('aria_preinvoice_local_draft_create_v1');
                localStorage.removeItem('aria_preinvoice_reservation_token_v1');
            } catch (error) {
                // Browser storage may be unavailable; server-side submit remains valid.
            }
        </script>
    <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>

    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(request()->routeIs('preinvoice.create')): ?>
        <script src="<?php echo e(asset('js/preinvoice-submit-safety.js')); ?>"></script>
    <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>

    <?php
        $messengerAllowed = \App\Support\MessengerAccess::allows(auth("web")->user());
        // A missing or unreadable messenger asset must never break an ERP page.
        $messengerAssetsReady = is_file(public_path('css/messenger.css'))
            && is_readable(public_path('css/messenger.css'));
        $appName = config('app.name', 'نرم افزار داخلی آریا گستر');
        $sectionDocumentTitle = trim((string) preg_replace('/\s+/u', ' ', strip_tags($__env->yieldContent('title'))));
        $componentDocumentTitle = isset($title)
            ? trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $title)))
            : '';
        $pageDocumentTitle = $sectionDocumentTitle !== '' ? $sectionDocumentTitle : $componentDocumentTitle;
        $documentTitle = match (true) {
            $pageDocumentTitle === '' => $appName,
            str_contains($pageDocumentTitle, $appName) => $pageDocumentTitle,
            default => $pageDocumentTitle.' | '.$appName,
        };
    ?>
    <title><?php echo e($documentTitle); ?></title>
    <?php echo $__env->yieldContent('meta'); ?>

    <script src="<?php echo e(asset('lib/jquery-3.7.1.js')); ?>"></script>

    <script src="<?php echo e(asset('lib/datatables.min.js')); ?>"></script>
    <script src="<?php echo e(asset('lib/datatables.bootstrap5.min.js')); ?>"></script>

    <script src="<?php echo e(asset('lib/select2.min.js')); ?>"></script>
    <script src="<?php echo e(asset('lib/bootstrap.bundle.min.js')); ?>"></script>
    <script src="<?php echo e(asset('lib/jalalidatepicker.min.js')); ?>"></script>

    <link rel="stylesheet" href="<?php echo e(asset('lib/bootstrap.rtl.min.css')); ?>">
    <link rel="stylesheet" href="<?php echo e(asset('lib/datatables.bootstrap5.min.css')); ?>">

    <link rel="stylesheet" href="<?php echo e(asset('lib/select2.min.css')); ?>">
    <link rel="stylesheet" href="<?php echo e(asset('lib/jalalidatepicker.min.css')); ?>">
    <link rel="stylesheet" href="<?php echo e(asset('css/Vazirmatn.css')); ?>">
    <link rel="stylesheet" href="<?php echo e(asset('css/admin-theme.css')); ?>">
    <link rel="stylesheet" href="<?php echo e(asset('css/admin.css')); ?>">

    <link rel="stylesheet" href="<?php echo e(asset('css/app-shell.css')); ?>?v=<?php echo e(filemtime(public_path('css/app-shell.css'))); ?>">
    <link rel="stylesheet" href="<?php echo e(asset('css/sidebar.css')); ?>?v=20261225-sidebar-icons-v2">
    <link rel="stylesheet" href="<?php echo e(asset('css/cheque-follow-up.css')); ?>?v=20261227">
    <?php echo app('Illuminate\Foundation\Vite')(['resources/css/app.css', 'resources/js/app.js']); ?>
    <link rel="stylesheet" href="<?php echo e(asset('css/personnel-leave-actions.css')); ?>?v=<?php echo e(filemtime(public_path('css/personnel-leave-actions.css'))); ?>">

    <?php echo $__env->yieldPushContent('styles'); ?>
    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($messengerAllowed && $messengerAssetsReady): ?>
        <link rel="stylesheet" href="<?php echo e(asset('css/messenger.css')); ?>?v=22-notifications1">
    <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
    <link rel="stylesheet" href="<?php echo e(asset('css/rial-inputs.css')); ?>?v=20261027a">
    <link id="app-theme-tokens" rel="stylesheet" href="<?php echo e(asset('css/app-theme.css')); ?>?v=20261025d">
    <link rel="stylesheet" href="<?php echo e(asset('css/mobile-work-nav.css')); ?>?v=<?php echo e(filemtime(public_path('css/mobile-work-nav.css'))); ?>" media="screen and (max-width: 991.98px)">
    <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(\App\Support\OtpPasswordSetup::requiresSetup(request())): ?>
        <link rel="stylesheet" href="<?php echo e(asset('css/erp-auth.css')); ?>?v=<?php echo e(filemtime(public_path('css/erp-auth.css'))); ?>">
    <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
    <script src="<?php echo e(asset('js/app-theme-compat.js')); ?>?v=20261025c" defer></script>
</head>
<?php
    $backFallbackUrl = \Illuminate\Support\Facades\Route::has('dashboard')
        ? route('dashboard')
        : url('/');
    $authenticatedUser = auth()->user();
    $mobileWorkNav ??= $authenticatedUser
        ? app(\App\Services\MobileWorkspaceNavigation::class)->forUser($authenticatedUser)
        : [];
    $userName = trim((string) ($authenticatedUser?->name ?: 'کاربر'));
    $userInitial = mb_substr($userName, 0, 1) ?: 'ک';
    $userRole = $authenticatedUser && method_exists($authenticatedUser, 'getRoleNames')
        ? $authenticatedUser->getRoleNames()->first()
        : null;
    $pageTitle = trim($__env->yieldContent('page-title'));
    if ($pageTitle === '') {
        $pageTitle = $pageDocumentTitle;
    }
    if ($pageTitle === '') {
        $pageTitle = $appName;
    }
?>
<body class="app-body"
      data-notifications-count-url="<?php echo e(route('notifications.unread-count', [], false)); ?>"
      data-notifications-latest-url="<?php echo e(route('notifications.latest', [], false)); ?>"
      data-notifications-read-all-url="<?php echo e(route('notifications.read-all', [], false)); ?>">
<div class="app-layout">
    <?php echo $__env->make('layouts.sidebar', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?>

    <div class="app-main-shell">
        <header class="app-topbar">
            <div class="app-topbar__start">
                <button type="button"
                        class="app-icon-btn app-menu-btn"
                        id="sidebarToggleBtn"
                        aria-label="باز کردن منوی اصلی"
                        aria-controls="appSidebar"
                        aria-expanded="false">
                    <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <path d="M4 6h16M4 12h16M4 18h16" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                    </svg>
                </button>
                <button type="button"
                        class="app-icon-btn app-desktop-sidebar-toggle"
                        id="sidebarCollapseBtn"
                        aria-label="جمع‌کردن سایدبار"
                        aria-pressed="false"
                        title="جمع‌کردن سایدبار">
                    <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <path d="M15 18l-6-6 6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </button>
                <img class="app-mobile-brand" src="<?php echo e(asset('logo.png')); ?>" alt="">
                <div class="app-topbar__titles">
                    <span class="app-topbar__app-name"><?php echo e($appName); ?></span>
                    <h1 class="app-page-title" title="<?php echo e($pageTitle); ?>"><?php echo e($pageTitle); ?></h1>
                </div>
            </div>

            <div class="app-topbar__actions">
                <a class="app-task-link" data-call-reminder hidden href="<?php echo e(route('dashboard', [], false)); ?>#wp-call-tasks">
                    کارهای من <b></b>
                </a>
                <?php echo $__env->make('layouts.theme-toggle', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?>
                <button class="app-icon-btn app-notification-btn"
                        type="button"
                        id="notifBell"
                        aria-controls="notifPanel"
                        aria-expanded="false"
                        aria-label="اعلان‌ها">
                    <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <path d="M18 8a6 6 0 10-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                    <span id="notifBadge" class="app-notification-badge d-none">0</span>
                    <span data-call-dot hidden aria-hidden="true"></span>
                </button>

                <button type="button"
                        class="app-back-btn"
                        id="appBackBtn"
                        data-fallback-url="<?php echo e($backFallbackUrl); ?>"
                        aria-label="بازگشت"
                        title="بازگشت">
                    <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                        <path d="M9 18l6-6-6-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                    <span class="app-back-btn__text">بازگشت</span>
                </button>

                <div class="dropdown">
                    <button class="app-user-toggle dropdown-toggle"
                            type="button"
                            data-bs-toggle="dropdown"
                            aria-expanded="false">
                        <span class="app-user-avatar" aria-hidden="true"><?php echo e($userInitial); ?></span>
                        <span class="app-user-copy">
                            <span class="app-user-name"><?php echo e($userName); ?></span>
                            <span class="app-user-role"><?php echo e($userRole ?: 'کاربر سامانه'); ?></span>
                        </span>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end app-user-menu">
                        <li class="app-user-menu__identity">
                            <strong><?php echo e($userName); ?></strong>
                        </li>
                        <li><hr class="dropdown-divider"></li>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(\Illuminate\Support\Facades\Route::has('profile.edit')): ?>
                            <li>
                                <a class="dropdown-item" href="<?php echo e(route('profile.edit')); ?>">
                                    <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                        <path d="M20 21a8 8 0 00-16 0M12 13a5 5 0 100-10 5 5 0 000 10z" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                                    </svg>
                                    پروفایل
                                </a>
                            </li>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($authenticatedUser?->canUseSellerBusinessCard()): ?>
                            <li>
                                <a class="dropdown-item" href="<?php echo e(route('seller-card.show')); ?>" <?php if(request()->routeIs('seller-card.*')): ?> aria-current="page" <?php endif; ?>>
                                    <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                        <rect x="3" y="5" width="18" height="14" rx="3" stroke="currentColor" stroke-width="1.8"/>
                                        <path d="M13 10h4m-4 4h4m-7 0H7m1.5-3v.1" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                                    </svg>
                                    کارت ویزیت من
                                </a>
                            </li>
                        <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
                        <li>
                            <form method="POST" action="<?php echo e(route('logout')); ?>">
                                <?php echo csrf_field(); ?>
                                <button class="dropdown-item text-danger" type="submit">
                                    <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                                        <path d="M10 17l5-5-5-5M15 12H3M14 3h5a2 2 0 012 2v14a2 2 0 01-2 2h-5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                                    </svg>
                                    خروج
                                </button>
                            </form>
                        </li>
                    </ul>
                </div>
            </div>
        </header>

        <main class="app-content <?php echo $__env->yieldContent('content_class'); ?>">
            <?php echo $__env->make('inventory-count-freeze.banner', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?>
            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(session('success')): ?>
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    <?php echo e(session('success')); ?>

                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="بستن"></button>
                </div>
            <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>

            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(session('error')): ?>
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <?php echo e(session('error')); ?>

                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="بستن"></button>
                </div>
            <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>

            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(!request()->routeIs('preinvoice.create', 'preinvoice.draft.edit') && isset($errors) && is_object($errors) && method_exists($errors, 'any') && $errors->any()): ?>
                <div class="alert alert-danger">
                    <div class="fw-bold mb-2">خطاها:</div>
                    <ul class="mb-0">
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::openLoop(); ?><?php endif; ?><?php $__currentLoopData = $errors->all(); $__env->addLoop($__currentLoopData); foreach($__currentLoopData as $error): $__env->incrementLoopIndices(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::startLoopIteration(); ?><?php endif; ?>
                            <li><?php echo e($error); ?></li>
                        <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::endLoop(); ?><?php endif; ?><?php endforeach; $__env->popLoop(); $loop = $__env->getLastLoop(); ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php \Livewire\Features\SupportCompiledWireKeys\SupportCompiledWireKeys::closeLoop(); ?><?php endif; ?>
                    </ul>
                </div>
            <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>

            <?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if(isset($slot) && $slot instanceof \Illuminate\Contracts\Support\Htmlable): ?>
                <?php echo e($slot); ?>

            <?php else: ?>
                <?php echo $__env->yieldContent('content'); ?>
            <?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
        </main>
    </div>
</div>
<?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($mobileWorkNav): ?>
    <?php echo $__env->make('layouts.mobile-work-nav', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?>
<?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>

<div id="notificationBackdrop" class="notification-backdrop" aria-hidden="true" hidden></div>
<section id="notifPanel" class="notif-panel" role="dialog" aria-modal="true" aria-hidden="true"
         aria-labelledby="notifPanelTitle" data-notification-surface data-filter="unread" data-per-page="6" data-page="1">
    <div class="notif-panel__head">
        <div class="notif-panel__heading">
            <span class="notif-panel__symbol" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
            <div><h3 id="notifPanelTitle">اعلان‌ها</h3>
            <p id="notifUnreadText" data-notification-count aria-live="polite">در حال دریافت…</p></div>
        </div>
        <button type="button" class="app-icon-btn notif-panel__close" id="notifCloseBtn" aria-label="بستن اعلان‌ها">
            <svg viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
            </svg>
        </button>
    </div>
    <a class="app-task-link" data-call-reminder hidden href="<?php echo e(route('dashboard', [], false)); ?>#wp-call-tasks">
        کارهای من <b></b>
    </a>
    <div class="notif-panel__tools">
        <form action="<?php echo e(route('notifications.read-all', [], false)); ?>" method="POST" data-notification-read-all>
            <?php echo csrf_field(); ?>
            <button type="submit" class="notif-tool-btn notif-tool-btn--primary" id="notifReadAllBtn" disabled><span aria-hidden="true">✓</span> خواندن همه اعلان‌ها</button>
        </form>
    </div>
    <div class="notif-feedback" data-notification-error hidden><span data-notification-error-text role="alert"></span> <button type="button" class="notif-tool-btn" data-notification-retry>تلاش مجدد</button></div>
    <div id="notifList" class="notif-list" data-notification-list aria-busy="true">
        <div class="notif-empty notif-empty--loading" role="status"><span class="notif-empty__icon" aria-hidden="true">…</span><span>در حال دریافت اعلان‌ها…</span></div>
    </div>
    <nav class="notif-pagination" aria-label="صفحه‌بندی اعلان‌ها" data-notification-pagination hidden>
        <button type="button" class="notif-tool-btn" data-notification-step="-1"><span class="notif-page-arrow" aria-hidden="true"></span> قبلی</button>
        <span data-notification-page-label aria-live="polite"></span>
        <button type="button" class="notif-tool-btn" data-notification-step="1">بعدی <span class="notif-page-arrow" aria-hidden="true"></span></button>
    </nav>
    <div class="notif-panel__foot">
        <a href="<?php echo e(route('notifications.index', [], false)); ?>">مشاهده صندوق اعلان‌ها <span aria-hidden="true">←</span></a>
    </div>
</section>

<script src="<?php echo e(asset('js/app-shell.js')); ?>?v=<?php echo e(filemtime(public_path('js/app-shell.js'))); ?>"></script>
<script defer src="<?php echo e(asset('js/personnel-leave-actions.js')); ?>?v=<?php echo e(filemtime(public_path('js/personnel-leave-actions.js'))); ?>"></script>
<?php echo $__env->make('auth.partials.otp-password-setup', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?>
<?php echo $__env->yieldPushContent('scripts'); ?>
<?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if BLOCK]><![endif]--><?php endif; ?><?php if($messengerAllowed && $messengerAssetsReady): ?>
    <?php echo $__env->make('messenger.widget', array_diff_key(get_defined_vars(), ['__data' => 1, '__path' => 1]))->render(); ?>
<?php elseif($messengerAllowed): ?>
    <div role="status" style="position:fixed;bottom:18px;left:18px;z-index:1000;background:#fff;color:#16354f;border:1px solid #cbd5e1;padding:10px 14px;border-radius:12px;font-size:12px;max-width:calc(100vw - 36px)">پیام‌رسان موقتاً در دسترس نیست؛ فایل‌های پیام‌رسان کامل نصب نشده‌اند.</div>
<?php endif; ?><?php if(\Livewire\Mechanisms\ExtendBlade\ExtendBlade::isRenderingLivewireComponent()): ?><!--[if ENDBLOCK]><![endif]--><?php endif; ?>
</body>
</html>
<?php /**PATH F:\aria\inv\resources\views/layouts/app.blade.php ENDPATH**/ ?>