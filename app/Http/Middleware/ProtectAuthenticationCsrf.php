<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;

/** Authentication writes must not inherit the legacy wildcard CSRF exemption. */
class ProtectAuthenticationCsrf extends ValidateCsrfToken
{
    protected function inExceptArray($request)
    {
        return false;
    }
}
