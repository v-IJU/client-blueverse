<?php

declare(strict_types=1);

namespace App\Core\Headless;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * POST {FRONTEND_REVALIDATE_URL}  header X-Revalidate-Secret  body {"tags": ["page:about", "content"]}
 * The frontend refreshes those tags (Next.js: revalidateTag), so an admin's change is live in seconds.
 * Queued with retries: a frontend that is briefly down never blocks saving in the admin panel.
 */
class RevalidateFrontend implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function handle(): void
    {
        $url = (string) config('starter.headless.revalidate_url');
        $tags = ContentChanges::take();
        if ($url === '' || $tags === []) {
            return;
        }

        try {
            Http::timeout(10)
                ->withHeaders(['X-Revalidate-Secret' => (string) config('starter.headless.revalidate_secret')])
                ->acceptJson()
                ->post($url, ['tags' => $tags])
                ->throw();
        } catch (Throwable $e) {
            ContentChanges::putBack($tags);   // the retry (or the next change) sends them again
            if ($this->job === null) {        // ran without a queue: log it, never break the request
                report($e);

                return;
            }
            throw $e;
        }
    }
}
