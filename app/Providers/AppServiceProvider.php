<?php

namespace App\Providers;

use App\Contracts\VisitorPassDelivery;
use App\Services\LogVisitorPassDelivery;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(VisitorPassDelivery::class, LogVisitorPassDelivery::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (config('app.force_https') || app()->environment('production')) {
            URL::forceScheme('https');
        }

        RateLimiter::for('verify-device', function (Request $request): array {
            $deviceId = $request->input('deviceId');
            $deviceKey = is_string($deviceId) ? $deviceId : 'unknown';
            $actorKey = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return [
                Limit::perMinute(660)->by(hash('sha256', $actorKey.'|'.$request->ip().'|'.$deviceKey)),
                Limit::perMinute(1800)->by(hash('sha256', $actorKey.'|'.$request->ip())),
            ];
        });

        RateLimiter::for('scanner-operations', function (Request $request): array {
            $deviceId = $request->input('deviceId');
            $deviceKey = is_string($deviceId) ? $deviceId : 'unidentified-device';
            $actorKey = $request->user()?->getAuthIdentifier() ?? $request->ip();

            return [
                Limit::perMinute(660)->by(hash('sha256', $actorKey.'|'.$request->ip().'|'.$deviceKey)),
                Limit::perMinute(1800)->by(hash('sha256', $actorKey.'|'.$request->ip())),
            ];
        });
    }
}
