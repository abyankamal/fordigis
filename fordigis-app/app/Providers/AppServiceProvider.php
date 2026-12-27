<?php

namespace App\Providers;

use App\Contracts\BudgetReservationServiceInterface;
use App\Contracts\TaxCalculationServiceInterface;
use App\Services\BudgetReservationService;
use App\Services\TaxCalculationService;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(
            TaxCalculationServiceInterface::class,
            TaxCalculationService::class
        );

        // Bind BudgetReservationService as singleton for state consistency during lifecycle
        $this->app->singleton(
            BudgetReservationServiceInterface::class,
            BudgetReservationService::class
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        Vite::prefetch(concurrency: 3);
    }
}
