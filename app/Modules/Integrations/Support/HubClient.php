<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Support;

use App\Modules\Integrations\Models\HubConnection;
use App\Modules\Integrations\Models\HubInstall;
use App\Modules\Integrations\Models\Integration;
use App\Modules\Integrations\Support\Hub\HubServer;
use App\Modules\Integrations\Support\Hub\ReconnectRequired;
use App\Modules\Integrations\Support\Hub\Signer;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The install's side of the Connect Hub. Same code for both cases:
 *   remote: INTEGRATIONS_HUB_URL set → the central hub (e.g. connect.example.com) does the OAuth
 *   local:  this app has its own provider keys → it is its own hub
 */
class HubClient
{
    public static function remote(): bool
    {
        return filled(config('integrations.hub.url')) && filled(config('integrations.hub.install_id')) && filled(config('integrations.hub.secret'));
    }

    /** Where to send the browser to connect a provider. */
    public static function connectUrl(string $provider, string $returnUrl, string $nonce): string
    {
        $payload = ['install' => self::installId(), 'provider' => $provider, 'return' => $returnUrl, 'nonce' => $nonce];
        $token = Signer::token($payload, self::secret());

        return self::remote()
            ? config('integrations.hub.url').'/integrations-hub/connect?t='.$token
            : route('integrations.hub.connect', ['t' => $token]);
    }

    /**
     * The hub sent the browser back: check the signature and nonce.
     *
     * @return array{connection: string, provider: string, account: string|null}
     */
    public static function complete(string $hubToken, string $expectedNonce): array
    {
        $result = Signer::verifyToken($hubToken, self::secret());
        if (! hash_equals($expectedNonce, (string) ($result['nonce'] ?? ''))) {
            throw new RuntimeException('This connection was started in another browser session. Please try again.');
        }
        if (! empty($result['error'])) {
            throw new RuntimeException((string) $result['error']);
        }

        return ['connection' => (string) $result['connection'], 'provider' => (string) $result['provider'], 'account' => $result['account'] ?? null];
    }

    /** A current access token for the integration (cached until shortly before it expires). */
    public static function accessToken(Integration $integration): string
    {
        $key = "integrations:token:{$integration->id}";
        $cached = Cache::get($key);
        if (is_string($cached)) {
            return $cached;
        }

        if (self::remote()) {
            $response = self::call('POST', '/api/integrations-hub/token', ['connection' => $integration->connection_ref]);
            if (in_array($response->status(), [404, 409, 410], true)) {
                throw new ReconnectRequired((string) ($response->json('message') ?: 'Access was removed. Please reconnect.'));
            }
            $response->throw();
            $token = (string) $response->json('access_token');
            $expires = (int) $response->json('expires_in', 3000);
        } else {
            $connection = self::localConnection($integration);
            $connection = app(HubServer::class)->accessToken($connection);
            $token = (string) $connection->access_token;
            $expires = (int) max(60, now()->diffInSeconds($connection->expires_at, false));
        }

        Cache::put($key, $token, now()->addSeconds(max(30, $expires - 120)));

        return $token;
    }

    /** The provider said the token is invalid (401): drop the cached one so the next call refreshes. */
    public static function forget(Integration $integration): void
    {
        Cache::forget("integrations:token:{$integration->id}");
    }

    public static function disconnect(Integration $integration): void
    {
        self::forget($integration);
        if (! $integration->connection_ref) {
            return;
        }
        try {
            if (self::remote()) {
                self::call('POST', '/api/integrations-hub/revoke', ['connection' => $integration->connection_ref]);
            } else {
                $connection = HubConnection::query()->find($integration->connection_ref);
                if ($connection) {
                    app(HubServer::class)->revoke($connection);
                }
            }
        } catch (\Throwable $e) {
            report($e); // removing it here still works
        }
    }

    /** "Test" button: can this install talk to the hub? */
    public static function ping(): bool
    {
        return ! self::remote() || self::call('GET', '/api/integrations-hub/ping', [])->successful();
    }

    private static function localConnection(Integration $integration): HubConnection
    {
        $connection = HubConnection::query()->find($integration->connection_ref);
        $local = HubServer::localInstall();
        if (! $connection || $connection->hub_install_id !== $local->id) {
            throw new ReconnectRequired('The saved connection was not found. Please reconnect.');
        }

        return $connection;
    }

    /** @param array<string, mixed> $data */
    private static function call(string $method, string $path, array $data): Response
    {
        $body = $method === 'GET' ? '' : (string) json_encode($data);
        $headers = Signer::headers(self::installId(), self::secret(), $method, $path, $body) + ['Accept' => 'application/json'];
        $request = Http::withHeaders($headers)->timeout((int) config('integrations.hub.timeout', 15));
        $url = config('integrations.hub.url').$path;

        return $method === 'GET' ? $request->get($url) : $request->withBody($body, 'application/json')->post($url);
    }

    private static function installId(): string
    {
        return self::remote() ? (string) config('integrations.hub.install_id') : HubInstall::LOCAL;
    }

    private static function secret(): string
    {
        return self::remote() ? (string) config('integrations.hub.secret') : HubServer::localSecret();
    }
}
