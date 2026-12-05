<?php

declare(strict_types=1);

namespace App\Core\Testing;

use Illuminate\Http\Request;

/**
 * Load tests from one machine look like one visitor (one IP), so rate limits would block them and
 * the report would show fake errors. A request with the secret header X-Load-Test-Key skips rate
 * limits. Off unless LOADTEST_KEY is set (32+ characters), and never in production unless
 * LOADTEST_ALLOW_PRODUCTION=true. QA Lab: launchkit-qa-lab, docs/ADD_A_PROJECT.md.
 */
class LoadTest
{
    public static function enabled(): bool
    {
        $key = (string) config('starter.load_test.key');

        return strlen($key) >= 32 && (! app()->isProduction() || (bool) config('starter.load_test.allow_production'));
    }

    public static function allowed(Request $request): bool
    {
        return self::enabled() && hash_equals((string) config('starter.load_test.key'), (string) $request->header('X-Load-Test-Key'));
    }
}
