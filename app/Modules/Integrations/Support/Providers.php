<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Support;

/**
 * Every service a client can connect. To add one: a definition here, OAuth details (if OAuth),
 * and a driver (Support/Mail/*Driver.php for mailboxes).
 */
class Providers
{
    /**
     * @return array<string, array{label: string, icon: string, description: string, oauth: bool, kind: string}>
     */
    public static function all(): array
    {
        return [
            'google' => [
                'label' => 'Gmail',
                'icon' => 'bi-google',
                'description' => 'Gmail or Google Workspace inbox. Sign in with Google and approve: emails become tickets, replies go out from the same address.',
                'oauth' => true,
                'kind' => 'email',
            ],
            'microsoft' => [
                'label' => 'Outlook / Microsoft 365',
                'icon' => 'bi-microsoft',
                'description' => 'Outlook.com or a Microsoft 365 work mailbox. Sign in with Microsoft and approve. Company accounts may need their IT admin to approve once.',
                'oauth' => true,
                'kind' => 'email',
            ],
            'imap' => [
                'label' => 'Other email (IMAP)',
                'icon' => 'bi-envelope-at',
                'description' => 'Any other mailbox (cPanel, Zoho, Hostinger…) with its IMAP and SMTP settings and password.',
                'oauth' => false,
                'kind' => 'email',
            ],
        ];
    }

    public static function label(string $provider): string
    {
        return self::all()[$provider]['label'] ?? ucfirst($provider);
    }

    public static function icon(string $provider): string
    {
        return self::all()[$provider]['icon'] ?? 'bi-plug';
    }

    public static function exists(string $provider): bool
    {
        return isset(self::all()[$provider]);
    }

    public static function isOAuth(string $provider): bool
    {
        return (bool) (self::all()[$provider]['oauth'] ?? false);
    }

    /**
     * OAuth endpoints and scopes. Only the hub (or a standalone install) uses these.
     *
     * @return array{authorize: string, token: string, scopes: list<string>, params: array<string, string>, revoke: string|null}
     */
    public static function oauth(string $provider): array
    {
        return match ($provider) {
            'microsoft' => (function () {
                $tenant = config('integrations.providers.microsoft.tenant', 'common');

                return [
                    'authorize' => "https://login.microsoftonline.com/{$tenant}/oauth2/v2.0/authorize",
                    'token' => "https://login.microsoftonline.com/{$tenant}/oauth2/v2.0/token",
                    // Microsoft Graph mail: read the inbox, mark read, send replies. offline_access = refresh token.
                    'scopes' => ['offline_access', 'openid', 'email', 'User.Read', 'Mail.ReadWrite', 'Mail.Send'],
                    'params' => ['prompt' => 'select_account'],
                    'revoke' => null, // Microsoft has no revoke endpoint; users remove access in their account
                ];
            })(),
            'google' => [
                'authorize' => 'https://accounts.google.com/o/oauth2/v2/auth',
                'token' => 'https://oauth2.googleapis.com/token',
                // Gmail API: read + label (mark read), send. Restricted scopes: see INTEGRATIONS.md (verification).
                'scopes' => ['openid', 'email', 'https://www.googleapis.com/auth/gmail.modify', 'https://www.googleapis.com/auth/gmail.send'],
                'params' => ['access_type' => 'offline', 'prompt' => 'consent', 'include_granted_scopes' => 'true'],
                'revoke' => 'https://oauth2.googleapis.com/revoke',
            ],
            default => throw new \InvalidArgumentException("No OAuth settings for [{$provider}]."),
        };
    }

    /** Settings → Integrations: show / allow one-click connect for this provider (IMAP is always on). */
    public static function enabled(string $provider): bool
    {
        return ! self::isOAuth($provider) || (bool) setting("integrations_{$provider}", true);
    }

    /** OAuth app keys present on THIS app (hub / standalone). */
    public static function hasLocalKeys(string $provider): bool
    {
        return filled(config("integrations.providers.{$provider}.client_id")) && filled(config("integrations.providers.{$provider}.client_secret"));
    }

    /** Can this install offer one-click connect for the provider? (through a hub, or its own keys) */
    public static function available(string $provider): bool
    {
        if (! self::isOAuth($provider)) {
            return true;
        }

        return self::enabled($provider) && (HubClient::remote() || self::hasLocalKeys($provider));
    }
}
