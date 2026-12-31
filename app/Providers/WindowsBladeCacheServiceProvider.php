<?php

namespace App\Providers;

use App\Support\View\WindowsBladeCacheFilesystem;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\Compilers\BladeCompiler;
use Illuminate\View\DynamicComponent;

class WindowsBladeCacheServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // This is a local Windows development fix; Linux and production use Laravel defaults.
        if (PHP_OS_FAMILY !== 'Windows' || ! $this->app->environment('local')) {
            return;
        }

        $config = $this->app['config'];
        $configured = $config->get('view.compiled');
        $default = $this->app->storagePath('framework/views');
        $normalise = static fn ($path) => strtolower(rtrim(str_replace('\\', '/', (string) $path), '/'));

        // Leave explicitly configured custom cache locations intact. Avoid old locked default files.
        if (! $configured || $normalise($configured) === $normalise($default)) {
            $config->set('view.compiled', $this->app->storagePath('framework/views-windows'));
        }

        // Match Laravel 12.64's compiler constructor and built-in component registration.
        // Register before the project's providers boot and register their custom directives.
        $this->app->singleton('blade.compiler', static function ($app) {
            $config = $app['config'];
            $compiler = new BladeCompiler(
                new WindowsBladeCacheFilesystem(),
                $config->get('view.compiled'),
                $config->get('view.relative_hash', false) ? $app->basePath() : '',
                $config->get('view.cache', true),
                $config->get('view.compiled_extension', 'php'),
                $config->get('view.check_cache_timestamps', true),
            );
            $compiler->component('dynamic-component', DynamicComponent::class);

            return $compiler;
        });
    }
}
