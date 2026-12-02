<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Settings > Headless > "Send website visitors to the frontend": when the public website is a separate
 * app (Next.js on client.com) and this one is only the admin + API (api.client.com), visitors who land
 * on a page here get a 301 to the same path on FRONTEND_URL. Old links and Google results keep working.
 *
 * Not redirected: signed-in staff (to preview the built-in site), form posts, robots.txt,
 * and the customer email confirmation link (it must be checked here, then it goes to the frontend).
 * Admin, API, /up, /storage, Horizon… aren't website routes, so this never runs for them.
 */
class HeadlessRedirect
{
    public function handle(Request $request, Closure $next): Response
    {
        if (self::active()
            && $request->isMethodSafe()
            && ! $request->user('web')
            && ! $request->routeIs('robots', 'customer.verification.verify')) {
            return redirect()->away(frontend_url($request->getRequestUri()) ?? '/', 301);
        }

        return $next($request);
    }

    public static function active(): bool
    {
        return (bool) setting('headless_redirect') && frontend_url() !== null;
    }
}
