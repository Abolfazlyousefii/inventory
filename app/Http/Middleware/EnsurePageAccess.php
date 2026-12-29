<?php

namespace App\Http\Middleware;

use App\Support\PageAccessCatalog;
use App\Support\SalesQueueAccess;
use App\Support\SellerReturnsAccess;
use App\Support\SensitiveAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePageAccess
{
    public function handle(Request $request, Closure $next, ?string $pageKey = null): Response
    {
        $page = $pageKey ? PageAccessCatalog::page($pageKey) : null;
        if ($pageKey !== null && $page === null) {
            return $this->denied($request, 'کلید دسترسی صفحه معتبر نیست.');
        }

        $user = $request->user();
        if (! $user) return redirect()->guest(route('login'));

        $routeName = $request->route()?->getName();
        if (SensitiveAccess::deniesRoute($user, $routeName)
            || ($page && SensitiveAccess::deniesPermission($user, $page['permission']))) {
            return $this->denied($request, 'شما مجوز انجام این عملیات را ندارید.');
        }
        if (SellerReturnsAccess::deniesRoute($user, $routeName)) {
            return $this->denied($request, 'شما به این گزارش دسترسی ندارید.');
        }
        $queue = SalesQueueAccess::route($user, $routeName);
        if ($queue === false || ($page && SalesQueueAccess::page($user, $page['permission']) === false)) {
            return $this->denied($request, 'شما به این صف دسترسی ندارید.');
        }
        if ($user->isAdministrator()) return $next($request);

        if ($pageKey === null && in_array($routeName, PageAccessCatalog::authenticatedRouteAllowlist(), true)) {
            return $next($request);
        }

        $permissions = $page ? [$page['permission']] : PageAccessCatalog::permissionsForRoute($routeName);
        if ($permissions === []) {
            return $this->denied($request, 'برای این مسیر، صفحه دسترسی معتبری تعریف نشده است.');
        }

        if ($page
            ? PageAccessCatalog::userCan($user, $page['permission'])
            : PageAccessCatalog::userCanRoute($user, $routeName)) {
            return $next($request);
        }

        return $this->denied($request, 'شما به این صفحه یا فرآیند دسترسی ندارید.');
    }

    private function denied(Request $request, string $message): Response
    {
        if ($request->expectsJson()) return response()->json(['message' => $message], 403);
        abort(403, $message);
    }
}
