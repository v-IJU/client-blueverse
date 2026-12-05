<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Support\Hub;

use App\Modules\Integrations\Models\HubConnection;
use App\Modules\Integrations\Models\HubInstall;
use App\Modules\Integrations\Support\Providers;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The Connect Hub: runs the OAuth sign-in with Google / Microsoft for an install, keeps the
 * refresh tokens, and hands out short-lived access tokens. The provider client secret and the
 * refresh tokens never leave this app.
 *
 * Flow:  install → GET /integrations-hub/connect?t=<signed>  → provider sign-in
 *        provider → GET /integrations-hub/callback/{provider} → install's return URL ?hub=<signed result>
 *        install → POST /api/integrations-hub/token (signed)   → access token (~1 h)
 */
class HubServer
{
    /** This app as a client of its own hub (standalone / hub mode). Secret derived from APP_KEY. */
    public static function localInstall(): HubInstall
    {
        $install = HubInstall::query()->firstOrNew(['install_id' => HubInstall::LOCAL]);
        $hosts = array_values(array_unique(array_filter([
            ...($install->allowed_hosts ?? []),
            (string) parse_url((string) config('app.url'), PHP_URL_HOST),
            app()->runningInConsole() ? null : request()->getHost(),
        ])));
        if (! $install->exists || $install->allowed_hosts !== $hosts || $install->secret !== self::localSecret() || ! $install->is_active) {
            $install->fill(['name' => 'This app', 'secret' => self::localSecret(), 'allowed_hosts' => $hosts, 'is_active' => true])->save();
        }

        return $install;
    }

    public static function localSecret(): string
    {
        return hash_hmac('sha256', 'integrations-hub-local', (string) config('app.key'));
    }

    /** Step 1: check the install's signed request, remember it, send the browser to the provider. */
    public function start(string $token): string
    {
        $install = $this->installFromToken($token);
        $payload = Signer::verifyToken($token, $install->secret);

        $provider = (string) ($payload['provider'] ?? '');
        $return = (string) ($payload['return'] ?? '');
        if (! Providers::isOAuth($provider) || ! Providers::hasLocalKeys($provider)) {
            throw new RuntimeException("This hub is not set up for {$provider} yet.");
        }
        if (! $install->allowsReturnTo($return)) {
            throw new RuntimeException('The return address is not registered for this install.');
        }

        $state = Str::random(40);
        $verifier = Str::random(64);
        Cache::put("integrations-hub:state:{$state}", [
            'install' => $install->id, 'provider' => $provider, 'return' => $return,
            'nonce' => (string) ($payload['nonce'] ?? ''), 'verifier' => $verifier,
        ], now()->addMinutes(15));

        $oauth = Providers::oauth($provider);

        return $oauth['authorize'].'?'.http_build_query([
            'client_id' => config("integrations.providers.{$provider}.client_id"),
            'redirect_uri' => self::callbackUrl($provider),
            'response_type' => 'code',
            'scope' => implode(' ', $oauth['scopes']),
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ] + $oauth['params']);
    }

    /**
     * Step 2: the provider sent the user back. Swap the code for tokens, store them, and build the
     * URL that takes the browser back to the install with a signed result.
     *
     * @param  array<string, mixed>  $query
     */
    public function callback(string $provider, array $query): string
    {
        $context = Cache::pull('integrations-hub:state:'.($query['state'] ?? ''));
        if (! is_array($context) || $context['provider'] !== $provider) {
            throw new RuntimeException('This sign-in link has expired. Please start again from the admin panel.');
        }
        /** @var HubInstall $install */
        $install = HubInstall::query()->findOrFail($context['install']);

        $result = ['nonce' => $context['nonce'], 'provider' => $provider];
        try {
            if (isset($query['error'])) {
                throw new RuntimeException(self::friendlyError((string) $query['error'], (string) ($query['error_description'] ?? '')));
            }
            $tokens = $this->exchange($provider, (string) ($query['code'] ?? ''), (string) $context['verifier']);
            if (empty($tokens['refresh_token'])) {
                throw new RuntimeException('The provider did not allow offline access. Please try again and approve all permissions.');
            }
            $connection = HubConnection::query()->create([
                'hub_install_id' => $install->id,
                'provider' => $provider,
                'account' => $this->account($provider, (string) $tokens['access_token']),
                'refresh_token' => $tokens['refresh_token'],
                'access_token' => $tokens['access_token'],
                'expires_at' => now()->addSeconds((int) ($tokens['expires_in'] ?? 3600)),
                'scopes' => explode(' ', (string) ($tokens['scope'] ?? '')),
            ]);
            $result += ['connection' => $connection->id, 'account' => $connection->account];
        } catch (RuntimeException|RequestException $e) {
            report($e);
            $result += ['error' => $e instanceof RequestException ? 'The provider refused the sign-in. Please try again.' : $e->getMessage()];
        }

        $separator = str_contains($context['return'], '?') ? '&' : '?';

        return $context['return'].$separator.'hub='.Signer::token($result, $install->secret);
    }

    /** A valid access token, refreshed when it's about to expire. */
    public function accessToken(HubConnection $connection): HubConnection
    {
        if ($connection->access_token && $connection->expires_at?->isAfter(now()->addMinutes(2))) {
            $connection->forceFill(['last_used_at' => now()])->save();

            return $connection;
        }

        $provider = $connection->provider;
        $oauth = Providers::oauth($provider);
        $response = Http::asForm()->timeout(20)->post($oauth['token'], [
            'client_id' => config("integrations.providers.{$provider}.client_id"),
            'client_secret' => config("integrations.providers.{$provider}.client_secret"),
            'grant_type' => 'refresh_token',
            'refresh_token' => $connection->refresh_token,
            'scope' => implode(' ', $oauth['scopes']),
        ]);

        if (in_array($response->json('error'), ['invalid_grant', 'unauthorized_client', 'interaction_required'], true)) {
            throw new ReconnectRequired('Access to '.($connection->account ?? 'the account').' was removed or expired. Please reconnect.');
        }
        $response->throw();

        $connection->forceFill([
            'access_token' => $response->json('access_token'),
            'expires_at' => now()->addSeconds((int) $response->json('expires_in', 3600)),
            // Microsoft sends a new refresh token each time; Google keeps the old one.
            'refresh_token' => $response->json('refresh_token') ?: $connection->refresh_token,
            'last_used_at' => now(),
        ])->save();

        return $connection;
    }

    public function revoke(HubConnection $connection): void
    {
        $revoke = Providers::oauth($connection->provider)['revoke'];
        if ($revoke) {
            try {
                Http::asForm()->timeout(10)->post($revoke, ['token' => $connection->refresh_token]);
            } catch (\Throwable $e) {
                report($e); // still forget it locally
            }
        }
        $connection->delete();
    }

    public static function callbackUrl(string $provider): string
    {
        return route('integrations.hub.callback', $provider);
    }

    private function installFromToken(string $token): HubInstall
    {
        $installId = (string) (Signer::peek($token)['install'] ?? '');
        if ($installId === HubInstall::LOCAL) {
            return self::localInstall();
        }
        if (! config('integrations.hub_server')) {
            throw new RuntimeException('This app is not a Connect Hub (INTEGRATIONS_HUB_SERVER).');
        }
        $install = HubInstall::query()->where('install_id', $installId)->where('is_active', true)->first();
        if (! $install) {
            throw new RuntimeException('Unknown install. Ask the hub administrator to register this site on the Connect Hub.');
        }

        return $install;
    }

    /** @return array<string, mixed> */
    private function exchange(string $provider, string $code, string $verifier): array
    {
        $oauth = Providers::oauth($provider);

        return Http::asForm()->timeout(20)->post($oauth['token'], [
            'client_id' => config("integrations.providers.{$provider}.client_id"),
            'client_secret' => config("integrations.providers.{$provider}.client_secret"),
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => self::callbackUrl($provider),
            'code_verifier' => $verifier,
        ])->throw()->json();
    }

    private function account(string $provider, string $accessToken): ?string
    {
        return match ($provider) {
            'microsoft' => (function () use ($accessToken) {
                $me = Http::withToken($accessToken)->timeout(15)->get('https://graph.microsoft.com/v1.0/me', ['$select' => 'mail,userPrincipalName'])->throw();

                return $me->json('mail') ?: $me->json('userPrincipalName');
            })(),
            'google' => Http::withToken($accessToken)->timeout(15)->get('https://gmail.googleapis.com/gmail/v1/users/me/profile')->throw()->json('emailAddress'),
            default => null,
        };
    }

    private static function friendlyError(string $error, string $description): string
    {
        return match (true) {
            $error === 'access_denied' => 'Permission was not given. Click Connect again and approve the permissions.',
            str_contains($description, 'AADSTS65001'), str_contains($description, 'admin') => 'Your Microsoft 365 administrator has to approve this app once. Send them the "IT admin approval link" shown on the Outlook card in Integrations.',
            default => 'Sign-in failed: '.Str::limit($description ?: $error, 200),
        };
    }
}
