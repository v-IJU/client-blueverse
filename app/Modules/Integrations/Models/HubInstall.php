<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An install (client site) allowed to use this Connect Hub.
 *
 * @property int $id
 * @property string $install_id
 * @property string $name
 * @property string $secret
 * @property list<string> $allowed_hosts
 * @property bool $is_active
 */
class HubInstall extends Model
{
    /** This app itself, when it connects its own accounts (hub or standalone mode). */
    public const LOCAL = 'local';

    protected $fillable = ['install_id', 'name', 'secret', 'allowed_hosts', 'is_active', 'last_seen_at'];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return ['secret' => 'encrypted', 'allowed_hosts' => 'array', 'is_active' => 'boolean', 'last_seen_at' => 'datetime'];
    }

    /** @return HasMany<HubConnection, $this> */
    public function connections(): HasMany
    {
        return $this->hasMany(HubConnection::class);
    }

    public function allowsReturnTo(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && in_array(strtolower($host), array_map('strtolower', $this->allowed_hosts), true);
    }
}
