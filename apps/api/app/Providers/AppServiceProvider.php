<?php

namespace App\Providers;

use App\Support\Ctx;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One security context per request / queued job (reset by the RequestContext middleware).
        $this->app->scoped(Ctx::class, fn () => new Ctx);
    }

    public function boot(): void
    {
        // Login callbacks, exports and ingestion are rate limited separately (specification section 4).
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute((int) config('portal.rate_limits.api'))
            ->by('u:'.(Ctx::userId() ?? $request->ip())));

        RateLimiter::for('auth', fn (Request $request) => Limit::perMinute((int) config('portal.rate_limits.auth'))
            ->by('a:'.$request->ip()));

        RateLimiter::for('exports', fn (Request $request) => Limit::perMinute((int) config('portal.rate_limits.exports'))
            ->by('e:'.(Ctx::userId() ?? $request->ip())));

        RateLimiter::for('ingest', fn (Request $request) => [
            Limit::perMinute((int) config('portal.rate_limits.ingest_device'))->by('d:'.(Ctx::get()->device?->id ?? $request->ip())),
            Limit::perMinute((int) config('portal.rate_limits.ingest_org'))->by('o:'.(Ctx::orgId() ?? 'none')),
        ]);
    }
}
