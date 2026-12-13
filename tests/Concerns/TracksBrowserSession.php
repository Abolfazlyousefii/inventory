<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Auth;

/** Opt-in cookie continuity for feature tests which make several browser requests. */
trait TracksBrowserSession
{
    private bool $trackBrowserSession = false;

    protected function trackBrowserSession(): void
    {
        $this->trackBrowserSession = true;
        // Laravel omits cookies from JSON requests unless credentials are enabled.
        $this->withCredentials();
    }

    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        $response = parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);

        if ($this->trackBrowserSession) {
            $name = (string) config('session.cookie');
            // Replay the actual Set-Cookie value, including any session rotation.
            // It is already encrypted by the response middleware.
            $cookie = $response->getCookie($name, false);
            if ($cookie !== null && $cookie->getValue() !== null) {
                $this->withUnencryptedCookie($name, $cookie->getValue());
            }
        }

        return $response;
    }

    protected function reloadPersistedBrowserSession(): void
    {
        // A feature test reuses the app, unlike two independent browser requests.
        // Drop in-memory state, not the persisted session, to verify the cookie
        // really restores authentication and the OTP proof on the next request.
        request()->session()->flush();
        Auth::forgetGuards();
        $this->app->forgetInstance('auth.driver');
    }

    protected function forgetBrowserSessionCookie(): void
    {
        $name = (string) config('session.cookie');
        unset($this->defaultCookies[$name], $this->unencryptedCookies[$name]);
    }
}
