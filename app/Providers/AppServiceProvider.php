<?php

namespace App\Providers;

use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\URL;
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
        // The UI is Bootstrap 5; without this, paginator links render with
        // Tailwind classes and look broken (see the audit log page).
        Paginator::useBootstrapFive();

        if ($this->app->isProduction()) {
            URL::forceScheme('https');
        }

        // Fail loudly rather than run with unencrypted cookies and sessions.
        if ($this->app->isProduction() && empty(config('app.key'))) {
            throw new \RuntimeException('APP_KEY is not set. Run "php artisan key:generate" and set it in .env.');
        }
    }
}
