<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Resolve on the worker because RateLimited does not serialize its release delay.
        $this->app->bind('salary-bill-email.rate-limiter', fn () =>
            (new RateLimited('salary-bill-emails'))->releaseAfter(120)
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('salary-bill-emails', fn () => Limit::perHour((int) config('mail.salary_bill_hourly_limit', 45)));

        Vite::prefetch(concurrency: 3);
    }
}
