<?php

declare(strict_types=1);

namespace App\Core\Headless;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Cache for the public Content API. Every content change (page, post, menu, slider, setting…)
 * bumps one version number, so all cached responses are fresh at once: no stale data, nothing to forget.
 * SaaS mode: the cache is per tenant (tenancy's cache bootstrapper), so tenants never see each other's content.
 */
class ContentCache
{
    private const VERSION_KEY = 'content-api.version';

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public static function remember(string $key, Closure $callback): mixed
    {
        $seconds = (int) config('starter.headless.cache_seconds', 300);
        if ($seconds <= 0) {
            return $callback();
        }

        return Cache::remember('content-api.'.self::version().'.'.app()->getLocale().'.'.$key, $seconds, $callback);
    }

    public static function version(): int
    {
        return (int) Cache::get(self::VERSION_KEY, 1);
    }

    /** Called by ContentChanges: every cached response is replaced on its next request. */
    public static function bump(): void
    {
        Cache::forever(self::VERSION_KEY, self::version() + 1);
    }
}
