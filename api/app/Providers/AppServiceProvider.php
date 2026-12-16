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
        $this->registerRateLimiters();
    }

    /**
     * Named limiters for the public website (M13).
     *
     * These MUST be named. An inline `throttle:5,60` derives its key from the
     * domain and the IP — never the path — so every unauthenticated throttled
     * route on the host shares one bucket: five quote submissions would lock the
     * same visitor out of /auth/login for the full hour. Naming the limiter
     * namespaces the key and keeps the buckets independent.
     */
    private function registerRateLimiters(): void
    {
        // Writes uploads to disk, so it carries the tightest limit on the site.
        RateLimiter::for('quote-submissions', fn (Request $request) => Limit::perHour(5)->by($request->ip()));

        // Guessing a reference is already hopeless (~40 bits); this only makes it slow.
        RateLimiter::for('quote-lookups', fn (Request $request) => Limit::perMinute(20)->by($request->ip()));

        // A draft preview is a Gotenberg conversion plus a full FPDI redraw — the
        // most expensive thing a translator can trigger. Keyed by user, not IP: a
        // shared office connection must not throttle a colleague, and an inline
        // throttle here would share one bucket with every other authenticated
        // route (see HANDOFF §6c — that mistake locked people out of login).
        // 20, not 6, since 2026-12-16: trying fonts and sizes renders once per try.
        RateLimiter::for('portal-previews', fn (Request $request) => Limit::perMinute(20)->by($request->user()?->id ?: $request->ip()));

        // The client answering a document request — the only write the client area
        // has. Keyed by the signed-in client, not the IP: a company office behind
        // one address must not throttle a second client on the same connection.
        RateLimiter::for('client-uploads', fn (Request $request) => Limit::perHour(30)->by(
            $request->user('client')?->id ?: $request->ip(),
        ));
    }
}
