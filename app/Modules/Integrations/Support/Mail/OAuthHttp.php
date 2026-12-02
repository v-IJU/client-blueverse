<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Support\Mail;

use App\Modules\Integrations\Models\Integration;
use App\Modules\Integrations\Support\HubClient;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** HTTP calls with the integration's access token; one retry with a fresh token after a 401. */
trait OAuthHttp
{
    /** @param callable(PendingRequest): Response $call */
    protected function api(Integration $integration, callable $call): Response
    {
        $response = $call(Http::withToken(HubClient::accessToken($integration))->acceptJson()->timeout(30)->retry(2, 500, throw: false));
        if ($response->status() === 401) {
            HubClient::forget($integration);
            $response = $call(Http::withToken(HubClient::accessToken($integration))->acceptJson()->timeout(30));
        }

        return $response->throw();
    }
}
