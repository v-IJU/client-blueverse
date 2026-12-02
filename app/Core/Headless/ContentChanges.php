<?php

declare(strict_types=1);

namespace App\Core\Headless;

use Illuminate\Support\Facades\Cache;

/**
 * Something on the website changed: clear the Content API cache and tell the frontend which
 * cache tags to refresh (Next.js revalidateTag). Called by the TouchesContent trait on content
 * models and by the Settings page.
 *
 * Tags sent: the specific ones ("page:about", "post:hello-world", "menus"…) plus "content", so a
 * frontend that tags every fetch with "content" refreshes everything with one tag.
 *
 * Debounced across processes: tags collect in the cache for a few seconds and ONE job sends them
 * all, so saving a page, a menu reorder or a 5,000-row import is one request to the frontend.
 */
class ContentChanges
{
    private const PENDING = 'content-api.pending-tags';

    private const SCHEDULED = 'content-api.revalidate-scheduled';

    /** Seconds to collect changes before telling the frontend. */
    public const DEBOUNCE = 5;

    /** @param  list<string>  $tags */
    public static function touch(array $tags): void
    {
        ContentCache::bump();

        if (! config('starter.headless.revalidate_url')) {
            return;
        }

        $pending = (array) Cache::get(self::PENDING, []);
        Cache::put(self::PENDING, array_values(array_unique([...$pending, ...$tags, 'content'])), 300);

        if (Cache::add(self::SCHEDULED, true, self::DEBOUNCE)) {
            // No queue worker (QUEUE_CONNECTION=sync): send after the response, so saving in the
            // admin never waits on, or fails because of, the frontend.
            config('queue.default') === 'sync'
                ? RevalidateFrontend::dispatchAfterResponse()
                : RevalidateFrontend::dispatch()->delay(now()->addSeconds(self::DEBOUNCE));
        }
    }

    /**
     * Tags collected since the last send (the job calls this).
     *
     * @return list<string>
     */
    public static function take(): array
    {
        $tags = (array) Cache::pull(self::PENDING, []);
        Cache::forget(self::SCHEDULED);

        return array_values(array_map('strval', $tags));
    }

    /** @param  list<string>  $tags */
    public static function putBack(array $tags): void
    {
        $pending = (array) Cache::get(self::PENDING, []);
        Cache::put(self::PENDING, array_values(array_unique([...$pending, ...$tags])), 300);
    }
}
