<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Models;

use App\Models\User;
use App\Modules\Integrations\Support\Providers;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A connected account (Gmail, Outlook, IMAP mailbox…).
 *
 * @property int $id
 * @property string $provider
 * @property string $name
 * @property string|null $account
 * @property string $status
 * @property string|null $connection_ref
 * @property array<string, mixed>|null $credentials
 * @property array<string, mixed>|null $settings
 * @property Carbon|null $last_sync_at
 * @property string|null $last_error
 * @property int $error_count
 */
class Integration extends Model
{
    public const CONNECTED = 'connected';

    public const ERROR = 'error';

    /** The account owner removed access, or the password changed: needs "Reconnect". */
    public const RECONNECT = 'reconnect';

    protected $fillable = ['provider', 'name', 'account', 'status', 'connection_ref', 'credentials', 'settings', 'last_sync_at', 'last_error', 'error_count', 'connected_by'];

    protected $hidden = ['credentials', 'connection_ref'];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'settings' => 'array',
            'last_sync_at' => 'datetime',
            'error_count' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function connectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'connected_by');
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings, $key, $default);
    }

    public function putSetting(string $key, mixed $value): void
    {
        $settings = $this->settings ?? [];
        data_set($settings, $key, $value);
        $this->settings = $settings;
    }

    public function isEmail(): bool
    {
        return in_array($this->provider, ['microsoft', 'google', 'imap'], true);
    }

    public function isOAuth(): bool
    {
        return $this->connection_ref !== null;
    }

    public function label(): string
    {
        return Providers::label($this->provider);
    }

    public function icon(): string
    {
        return Providers::icon($this->provider);
    }

    public function markHealthy(): void
    {
        $settings = $this->settings ?? [];
        unset($settings['login_failures'], $settings['login_failing_since'], $settings['retry_after']);
        $this->forceFill(['status' => self::CONNECTED, 'last_error' => null, 'error_count' => 0, 'last_sync_at' => now(), 'settings' => $settings])->save();
    }

    /** Not before this time (back-off after errors, IMAP interval). */
    public function waitingUntil(): ?Carbon
    {
        $at = $this->setting('retry_after');

        return $at ? Carbon::parse($at) : null;
    }
}
