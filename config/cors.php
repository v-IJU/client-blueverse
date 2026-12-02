<?php

/*
 * CORS: which other websites may call this app's API from a browser.
 * Needed when a separate frontend (Next.js on app.client.com) calls /api/... from visitors' browsers,
 * e.g. the contact form. Server-side fetches (Next.js server components) don't need CORS.
 *
 *   CORS_ALLOWED_ORIGINS=https://client.com,https://www.client.com   (comma separated)
 *   empty → FRONTEND_URL, and if that's empty too → no other origin is allowed.
 */
$origins = array_values(array_filter(array_map(
    fn ($o) => rtrim(trim($o), '/'),
    explode(',', (string) (env('CORS_ALLOWED_ORIGINS') ?: env('FRONTEND_URL', '')))
)));

return [
    'paths' => ['api/*'],
    'allowed_methods' => ['*'],
    'allowed_origins' => $origins,
    // Amplify / Vercel preview deploys: CORS_ALLOWED_ORIGIN_PATTERNS=#^https://[a-z0-9-]+\.client\.amplifyapp\.com$#
    'allowed_origins_patterns' => array_values(array_filter([env('CORS_ALLOWED_ORIGIN_PATTERNS')])),
    'allowed_headers' => ['*'],
    'exposed_headers' => [],
    'max_age' => 3600,
    // Tokens go in the Authorization header, not cookies, so no credentials.
    'supports_credentials' => false,
];
