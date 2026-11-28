<?php

namespace App\Providers;

use App\Http\Controllers\SalaryEstimationWorkspaceController;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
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

        Event::listen(MessageSent::class, function (MessageSent $event): void {
            $id = $event->data['salaryBillDeliveryLogId'] ?? null;
            if ($id !== null) {
                DB::table('salary_bill_email_logs')->where('id', $id)->where('status', 'queued')->update([
                    'status' => 'sent',
                    'sent_at' => now(),
                    'error_message' => null,
                    'retry_templates' => null,
                    'updated_at' => now(),
                ]);
            }
        });

        if (! $this->app->routesAreCached()) {
            Route::middleware(['web', 'auth'])
                ->prefix('reports/email-delivery-logs')
                ->name('reports.email-delivery-logs.')
                ->controller(SalaryEstimationWorkspaceController::class)
                ->group(function (): void {
                    Route::get('/', 'emailDeliveryLogsPage')->name('index');
                    Route::post('/resend', 'resendEmailDeliveryLogs')->name('resend');
                    Route::delete('/bulk-delete', 'bulkDeleteEmailDeliveryLogs')->name('bulk-delete');
                });
        }

        Vite::prefetch(concurrency: 3);
    }
}
