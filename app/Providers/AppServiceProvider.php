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
        RateLimiter::for('temp-groww-sync-cron', function (Request $request) {
            $perMinute = max(1, (int) config('services.groww_temp_prev_day_sync.rate_limit_per_minute', 10));

            return Limit::perMinute($perMinute)->by((string) $request->ip());
        });
    }
}
