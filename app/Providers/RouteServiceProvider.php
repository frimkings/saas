<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/dashboard';

    /**
     * The controller namespace for the application.
     *
     * When present, controller route declarations will automatically be prefixed with this namespace.
     *
     * @var string|null
     */
    // protected $namespace = 'App\\Http\\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::prefix('api')
                ->middleware('api')
                ->namespace($this->namespace)
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->namespace($this->namespace)
                ->group(base_path('routes/web.php'));

            // Patients' receipt links: no middleware group at all (see the file).
            Route::group([], base_path('routes/receipt-links.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by(optional($request->user())->id ?: $request->ip());
        });
        // Ordering page for clinics not on Nexus (OpticalOrderPageController): its own counters, per address.
        // Wrong PINs are also counted per page and lock it (OpticalOrderPageService::checkPin).
        RateLimiter::for('order-page', fn (Request $request) => Limit::perMinute(60)->by('order-page|'.$request->ip()));
        RateLimiter::for('order-page-pin', fn (Request $request) => Limit::perMinute(10)->by('order-page-pin|'.$request->ip()));
        RateLimiter::for('order-page-send', fn (Request $request) => Limit::perMinute(20)->by('order-page-send|'.$request->ip()));
    }
}
