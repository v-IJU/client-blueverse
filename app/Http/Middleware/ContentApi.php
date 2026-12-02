<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Localization\Locales;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

/**
 * Public Content API (/api/v1/content/…): language and caching.
 *   ?lang=ta  (or the Accept-Language header) → pages, posts and menu labels in that language,
 *              when it's enabled in Settings → Languages and a published translation exists.
 *   GET responses: Cache-Control public, so a CDN / the frontend's fetch cache can keep them briefly.
 */
class ContentApi
{
    public function handle(Request $request, Closure $next): Response
    {
        $requested = (string) ($request->query('lang') ?: substr((string) $request->header('Accept-Language'), 0, 2));
        App::setLocale(Locales::isEnabled($requested) ? $requested : Locales::default());

        $response = $next($request);

        // Live endpoints (website chat) opt out with "no-store"; everything else may be cached briefly.
        if ($request->isMethod('GET') && $response->getStatusCode() === 200 && ! str_contains((string) $response->headers->get('Cache-Control'), 'no-store')) {
            $response->headers->set('Cache-Control', 'public, max-age=60, stale-while-revalidate=300');
            $response->headers->set('Vary', 'Accept-Language');
            $response->headers->set('Content-Language', App::getLocale());
        }

        return $response;
    }
}
