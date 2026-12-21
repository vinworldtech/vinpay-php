<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Laravel;

use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use VinWorld\VinPay\VinPay;

final class VinPayServiceProvider extends ServiceProvider
{
    private const CONFIG = __DIR__ . '/../../config/vinpay.php';

    public function register(): void
    {
        $this->mergeConfigFrom(self::CONFIG, 'vinpay');
        $this->app->singleton(VinPayManager::class);
        // Built on first use, so an app without keys still boots.
        $this->app->singleton(VinPay::class, static fn (Container $app): VinPay => $app->make(VinPayManager::class)->using());
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([self::CONFIG => $this->app->configPath('vinpay.php')], 'vinpay-config');
        }
    }
}
