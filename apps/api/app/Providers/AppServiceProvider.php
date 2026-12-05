<?php

namespace App\Providers;

use App\Support\Ctx;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Filesystem\LocalFilesystemAdapter as LaravelLocalDisk;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ServiceProvider;
use League\Flysystem\Local\LocalFilesystemAdapter as LocalAdapter;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;
use League\Flysystem\Visibility;
use League\MimeTypeDetection\ExtensionMimeTypeDetector;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One security context per request / queued job (reset by the RequestContext middleware).
        $this->app->scoped(Ctx::class, fn () => new Ctx);
    }

    public function boot(): void
    {
        self::localDisksWithoutFileinfo();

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

    /**
     * Flysystem's local adapter detects MIME types with PHP's `fileinfo` extension and cannot even be
     * constructed without it ("Class finfo not found"). Some shared hosts ship PHP without that
     * extension; there, local disks guess the type from the file extension instead. Uploaded media is
     * still verified by its own content signature (Domain/Media/ContentInspector), so nothing
     * security-relevant relies on this guess. With fileinfo installed nothing changes.
     */
    public static function localDisksWithoutFileinfo(bool $force = false): void
    {
        if (! $force && extension_loaded('fileinfo')) {
            return;
        }

        Storage::extend('local', function ($app, array $config) {
            $visibility = PortableVisibilityConverter::fromArray(
                $config['permissions'] ?? [],
                $config['directory_visibility'] ?? $config['visibility'] ?? Visibility::PRIVATE,
            );
            $links = ($config['links'] ?? null) === 'skip' ? LocalAdapter::SKIP_LINKS : LocalAdapter::DISALLOW_LINKS;
            $adapter = new LocalAdapter(
                $config['root'], $visibility, $config['lock'] ?? LOCK_EX, $links,
                new ExtensionMimeTypeDetector,
                lazyRootCreation: $config['lazy_root_creation'] ?? false,
            );

            // $this is the FilesystemManager here: Storage::extend() binds the closure to it.
            return (new LaravelLocalDisk($this->createFlysystem($adapter, $config), $adapter, $config))
                ->diskName($config['name'] ?? 'local')
                ->shouldServeSignedUrls($config['serve'] ?? false, fn () => $app['url']);
        });
    }
}
