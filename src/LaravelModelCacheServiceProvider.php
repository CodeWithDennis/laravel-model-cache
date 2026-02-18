<?php

declare(strict_types=1);

namespace CodeWithDennis\LaravelModelCache;

use CodeWithDennis\LaravelModelCache\Console\PrewarmCacheCommand;
use Illuminate\Support\ServiceProvider;

/**
 * Registers model-cache config and the prewarm Artisan command.
 */
class LaravelModelCacheServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/model-cache.php', 'model-cache');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                PrewarmCacheCommand::class,
            ]);
        }
    }
}
