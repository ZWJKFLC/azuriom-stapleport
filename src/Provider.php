<?php

namespace Azuriom\Plugin\Stapleport;

use Azuriom\Extensions\Plugin\BasePluginServiceProvider;
use Illuminate\Support\Facades\Route;

final class Provider extends BasePluginServiceProvider
{
    public function boot(): void
    {
        $this->loadViews();
        if ($this->app->runningInConsole()) {
            $this->commands([Scan::class]);
        }
        payment_manager()->registerPaymentMethod('stapleport', Method::class);
        if (!$this->app->routesAreCached()) {
            Route::middleware(['web', 'auth', 'throttle:60,1'])
                ->get('/stapleport/checkout/{gateway}/{payment}', [Checkout::class, 'show'])
                ->name('stapleport.checkout');
        }
    }
}
