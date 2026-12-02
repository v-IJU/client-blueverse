<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An OAuth connection held by the hub (refresh token stays here).
 *
 * @property string $id
 * @property int $hub_install_id
 * @property string $provider
 * @property string|null $account
 * @property string $refresh_token
 * @property string|null $access_token
 * @property Carbon|null $expires_at
 */
class HubConnection extends Model
{
    use HasUuids;

    protected $fillable = ['hub_install_id', 'provider', 'account', 'refresh_token', 'access_token', 'expires_at', 'scopes', 'last_used_at'];

    protected $hidden = ['refresh_token', 'access_token'];

    protected function casts(): array
    {
        return [
            'refresh_token' => 'encrypted',
            'access_token' => 'encrypted',
            'expires_at' => 'datetime',
            'scopes' => 'array',
            'last_used_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<HubInstall, $this> */
    public function install(): BelongsTo
    {
        return $this->belongsTo(HubInstall::class, 'hub_install_id');
    }
}
