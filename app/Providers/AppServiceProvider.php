<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('irrigation-device', function (Request $request): Limit {
            // Sulama cihazının kendi kotası var; açık paneller dolu olsa da durdurma komutunu alabilmeli.
            $bucket = $request->routeIs('api.v1.irrigation.sync') ? 'irrigation-sync|' : '';

            return Limit::perMinute(60)->by($bucket.$request->ip());
        });
    }
}
