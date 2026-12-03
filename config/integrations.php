<?php

/*
|--------------------------------------------------------------------------
| Integrations: one-click "Connect Gmail / Outlook" and other services
|--------------------------------------------------------------------------
| Clients never create API keys. Dhina Technologies registers ONE app with
| Google and Microsoft, on ONE central "Connect Hub" (connect.dhinatech.com).
| Every LaunchKit install connects through that hub. INTEGRATIONS.md has the full guide.
|
| Three ways an install can run:
|   1. Through the central hub (normal for client sites):
|        INTEGRATIONS_HUB_URL, INTEGRATIONS_HUB_INSTALL_ID, INTEGRATIONS_HUB_SECRET
|      (the hub admin runs: php artisan integrations:hub-install "Client name" https://client.com)
|   2. As the hub itself (connect.dhinatech.com): INTEGRATIONS_HUB_SERVER=true + the provider
|      keys below. It also connects its own mailboxes directly.
|   3. Standalone with its own provider keys (e.g. a client with their own Microsoft app):
|      just the provider keys below. This app is then its own hub.
| With none of these, only "Other email (IMAP)" is available.
*/

return [

    'hub' => [
        'url' => rtrim((string) env('INTEGRATIONS_HUB_URL', ''), '/'),
        'install_id' => env('INTEGRATIONS_HUB_INSTALL_ID'),
        'secret' => env('INTEGRATIONS_HUB_SECRET'),
        'timeout' => 15,
    ],

    // This app serves other installs (the central Connect Hub).
    'hub_server' => (bool) env('INTEGRATIONS_HUB_SERVER', false),

    // OAuth apps (only on the hub or a standalone install). Redirect URI to register with the provider:
    //   https://<this app>/integrations-hub/callback/{provider}
    'providers' => [
        'microsoft' => [
            'client_id' => env('MICROSOFT_CLIENT_ID'),
            'client_secret' => env('MICROSOFT_CLIENT_SECRET'),
            'tenant' => env('MICROSOFT_TENANT', 'common'), // common = any work/school or personal account
        ],
        'google' => [
            'client_id' => env('GOOGLE_CLIENT_ID'),
            'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        ],
    ],

    'mail' => [
        'fetch_batch' => (int) env('INTEGRATIONS_FETCH_BATCH', 50),   // emails per mailbox per run (every minute)
        'max_attachment_mb' => (int) env('INTEGRATIONS_MAX_ATTACHMENT_MB', 20),
        'first_sync_hours' => 24,                                      // on connect: fetch mail from the last 24 h
        // IMAP logs in on every check: every 2 min = 720 logins a day (Gmail is happier than at 1 min).
        // Microsoft / Gmail API (OAuth) mailboxes are checked every minute.
        'imap_interval' => (int) env('INTEGRATIONS_IMAP_INTERVAL', 2),
        // A refused login is retried (2, 4, 8, 15 min…). "Reconnect needed" only after this many refusals in a row
        // over at least this many minutes. Then it still retries once an hour, in case the server was the problem.
        'login_failures_before_reconnect' => 5,
        'login_failing_minutes_before_reconnect' => 30,
    ],
];
