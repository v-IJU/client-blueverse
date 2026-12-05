<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Core\Testing\LoadTest;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/** Laravel's "throttle" middleware, skipped for load-test requests (App\Core\Testing\LoadTest). */
class ThrottleRequestsUnlessLoadTest extends ThrottleRequests
{
    public function handle($request, Closure $next, $maxAttempts = 60, $decayMinutes = 1, $prefix = ''): Response
    {
        if ($request instanceof Request && LoadTest::allowed($request)) {
            return $next($request);
        }

        // Same arguments as received: Laravel tells named limiters ("throttle:content") apart by their count.
        return parent::handle(...func_get_args());
    }
}
