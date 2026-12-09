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
     * The path to your application's "home" route.
     *
     * Typically, users are redirected here after authentication.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * Define your route model bindings, pattern filters, and other route configuration.
     */
    public function boot(): void
    {
        Route::pattern('clubId', '[0-9]+');
        Route::pattern('memberId', '[0-9]+');
        Route::pattern('walletId', '[0-9]+');
        Route::pattern('activityId', '[0-9]+');
        Route::pattern('expenseId', '[0-9]+');

        $isLocalOrDev = in_array(config('app.env'), ['local', 'development', 'dev', 'staging'], true);

        RateLimiter::for('api', function (Request $request) use ($isLocalOrDev) {
            if ($isLocalOrDev) {
                return Limit::none();
            }

            $key = $request->user()?->id ?: $request->user('api')?->id ?: $request->ip();

            return Limit::perMinute((int) env('API_RATE_LIMIT_PER_MINUTE', 300))->by($key);
        });

        RateLimiter::for('clubs', function (Request $request) use ($isLocalOrDev) {
            if ($isLocalOrDev) {
                return Limit::none();
            }

            $key = $request->user()?->id ?: $request->user('api')?->id ?: $request->ip();

            return Limit::perMinute((int) env('CLUBS_RATE_LIMIT_PER_MINUTE', 300))->by($key);
        });

        RateLimiter::for('auth-strict', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        $this->routes(function () {
            Route::middleware('api')
                ->prefix('api')
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->group(base_path('routes/web.php'));
        });
    }
}
