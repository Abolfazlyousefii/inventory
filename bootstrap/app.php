<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Http\Middleware\ConvertRialCurrencyInputs;
use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\EnsureOtpPasswordSetup;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\RoutePermissionMiddleware;
use App\Http\Middleware\CheckRoleOrRoutePermission;
use App\Http\Middleware\EnsurePageAccess;
use App\Http\Middleware\EnsureActiveCustomer;
use App\Http\Middleware\RetireCommercialCommissionAutomation;
use App\Http\Middleware\SlowRequestDiagnosticsMiddleware;
use App\Http\Middleware\RequestDrivenSiteReconciliation;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Log;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([
        __DIR__.'/../app/Console/Commands',
        \App\Console\Commands\RecoverWeeklySalesQuotaPeriod::class,
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        $trustedProxies = array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', '')))));
        if ($trustedProxies !== []) {
            $middleware->trustProxies(
                at: $trustedProxies,
                headers: Request::HEADER_X_FORWARDED_FOR
                    | Request::HEADER_X_FORWARDED_HOST
                    | Request::HEADER_X_FORWARDED_PORT
                    | Request::HEADER_X_FORWARDED_PROTO,
            );
        }

        $middleware->validateCsrfTokens(except: [
            '*',
        ]);

        $middleware->prependToGroup('web', SlowRequestDiagnosticsMiddleware::class);
        $middleware->appendToGroup('web', ConvertRialCurrencyInputs::class);
        $middleware->appendToGroup('web', EnsureActiveUser::class);
        $middleware->appendToGroup('web', EnsureOtpPasswordSetup::class);
        $middleware->appendToGroup('web', RequestDrivenSiteReconciliation::class);

        $middleware->alias([
            'role' => CheckRoleOrRoutePermission::class,
            'permission' => CheckPermission::class,
            'route.permission' => RoutePermissionMiddleware::class,
            'page.access' => EnsurePageAccess::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'customer.active' => EnsureActiveCustomer::class,
            'retired.commission.automation' => RetireCommercialCommissionAutomation::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['national_code']);

        $exceptions->report(function (TokenMismatchException $exception) {
            $request = request();
            $cookieName = (string) config('session.cookie');
            $sessionId = $request->hasSession() ? (string) $request->session()->getId() : '';
            $items = $request->input('items', []);

            Log::warning('CSRF token mismatch', [
                'method' => $request->method(),
                'route' => $request->route()?->getName(),
                'authenticated' => $request->user() !== null,
                'user_id' => $request->user()?->getAuthIdentifier(),
                'session_id_hash' => $sessionId !== '' ? hash('sha256', $sessionId) : null,
                'csrf_header_present' => $request->headers->has('x-csrf-token') || $request->headers->has('x-xsrf-token'),
                'csrf_body_present' => $request->request->has('_token'),
                'session_cookie_present' => $cookieName !== '' && $request->cookies->has($cookieName),
                'content_type' => $request->getContentTypeFormat(),
                'content_length' => (int) $request->headers->get('content-length', 0),
                'input_count' => count($request->all()),
                'variant_count' => is_array($items) ? count($items) : 0,
            ]);
        });

        $exceptions->report(function (\Throwable $exception) {
            if (app()->bound('request') && request()->is('login', 'login/otp/*', 'password/otp-setup')) {
                Log::error('Authentication request failed', [
                    'route' => request()->route()?->getName(),
                    'exception_type' => $exception::class,
                ]);
                return false; // Do not log request data, SQL bindings or provider response bodies.
            }
            return null;
        });

        $exceptions->render(function (TokenMismatchException $exception, Request $request) {
            if ($request->expectsJson()) {
                return response()->json([
                    'ok' => false,
                    'message' => 'نشست کاربری شما تغییر کرده یا منقضی شده است.',
                ], 419);
            }

            return null;
        });

        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) {
            $status = $exception->getStatusCode();
            if (!in_array($status, [403, 404], true)
                || !$request->routeIs('commercial.sales-activity.quota-requests.*')
                || $request->route('uuid') === null) {
                return null;
            }

            // A drawer can outlive a team assignment. Never reveal whether a hidden UUID exists.
            $message = 'این درخواست در کارتابل شما در دسترس نیست. فهرست «منتظر اقدام» را تازه کنید. اگر درخواست را نمی‌بینید، از مسئول فروش بخواهید مدیر تأییدکننده و عضویت فروشنده در تیم را بررسی کند.';
            $headers = ['Cache-Control' => 'private, no-store'];
            if ($request->expectsJson() || $request->ajax() || !$request->isMethod('GET')) {
                return response()->json([
                    'ok' => false,
                    'code' => 'quota_request_unavailable',
                    'message' => $message,
                ], $status, $headers);
            }

            return response($message, $status, $headers + ['Content-Type' => 'text/plain; charset=UTF-8']);
        });

        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) {
            if ($exception->getStatusCode() !== 419 || ! $request->is('login', 'login/otp/*', 'password/otp-setup')) {
                return null;
            }
            $message = 'نشست ورود تغییر کرده یا پایان یافته است. صفحه را دوباره باز کنید و تلاش کنید.';
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'message' => $message], 419);
            }
            return response()->view('errors.auth-request', [
                'message' => $message,
                'returnUrl' => $request->is('login') ? route('login') : route('login.otp'),
            ], 419);
        });

        $exceptions->render(function (TooManyRequestsHttpException $exception, Request $request) {
            if ($request->expectsJson() || ! $request->is('login/otp/*', 'password/otp-setup')) {
                return null;
            }
            $seconds = (int) ($exception->getHeaders()['Retry-After'] ?? 60);
            return response()->view('errors.auth-request', [
                'message' => 'تعداد درخواست‌ها بیش از حد مجاز است. لطفاً پس از '.$seconds.' ثانیه دوباره تلاش کنید.',
                'returnUrl' => route('login.otp'),
            ], 429, $exception->getHeaders());
        });

        $exceptions->render(function (LockTimeoutException $exception, Request $request) {
            if ($request->expectsJson() || ! $request->is('login', 'login/otp/*', 'password/otp-setup')) {
                return null;
            }
            return response()->view('errors.auth-request', [
                'message' => 'درخواست دیگری در حال پردازش است. کمی بعد دوباره تلاش کنید.',
                'returnUrl' => $request->is('login') ? route('login') : route('login.otp'),
            ], 409);
        });
    })->create();
