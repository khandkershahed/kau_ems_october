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
        if (! $this->app->configurationIsCached()) {
            $config = $this->app['config'];
            $config->set([
                'mail.salary_bill_delay_seconds' => $config->get('mail.salary_bill_delay_seconds', env('MAIL_SALARY_BILL_DELAY_SECONDS', 20)),
                'mail.salary_bill_hourly_limit' => $config->get('mail.salary_bill_hourly_limit', env('MAIL_SALARY_BILL_HOURLY_LIMIT', 170)),
            ]);
        }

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
        RateLimiter::for('salary-bill-emails', fn () => Limit::perHour((int) config('mail.salary_bill_hourly_limit', 170)));

        Vite::prefetch(concurrency: 3);
    }
}
