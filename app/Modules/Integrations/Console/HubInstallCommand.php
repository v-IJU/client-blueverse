<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Console;

use App\Modules\Integrations\Models\HubInstall;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * On the Connect Hub: register a client site and print the three .env lines for it.
 *   php artisan integrations:hub-install "Acme Pvt Ltd" https://acme.com https://www.acme.com
 *   php artisan integrations:hub-install --list
 *   php artisan integrations:hub-install --disable=acme-3f9k
 */
class HubInstallCommand extends Command
{
    protected $signature = 'integrations:hub-install {name? : Client name} {urls?* : Admin URL(s) of the site} {--list} {--disable=} {--rotate= : New secret for an install id}';

    protected $description = 'Connect Hub: register a client site that may use one-click connect';

    public function handle(): int
    {
        if (! config('integrations.hub_server')) {
            $this->warn('INTEGRATIONS_HUB_SERVER is not true on this app: it will not accept other installs until it is.');
        }

        if ($this->option('list')) {
            $this->table(['Install id', 'Name', 'Hosts', 'Active', 'Connections', 'Last seen'], HubInstall::query()->withCount('connections')->get()
                ->map(fn (HubInstall $i) => [$i->install_id, $i->name, implode(', ', $i->allowed_hosts), $i->is_active ? 'yes' : 'no', $i->getAttribute('connections_count'), $i->last_seen_at?->diffForHumans() ?? '—']));

            return self::SUCCESS;
        }

        if ($id = $this->option('disable')) {
            $updated = HubInstall::query()->where('install_id', $id)->update(['is_active' => false]);
            $this->info($updated ? "Disabled {$id}: its sites can no longer connect or get tokens." : "No install {$id}.");

            return $updated ? self::SUCCESS : self::FAILURE;
        }

        if ($id = $this->option('rotate')) {
            $install = HubInstall::query()->where('install_id', $id)->firstOrFail();
            $secret = Str::random(64);
            $install->update(['secret' => $secret]);
            $this->printEnv($install, $secret);

            return self::SUCCESS;
        }

        $name = (string) ($this->argument('name') ?? $this->ask('Client name'));
        $urls = (array) ($this->argument('urls') ?: [$this->ask('Site URL (https://client.com)')]);
        $hosts = array_values(array_filter(array_map(fn ($u) => parse_url(str_contains((string) $u, '://') ? (string) $u : 'https://'.$u, PHP_URL_HOST), $urls)));
        if (! $hosts) {
            $this->error('Give at least one site URL.');

            return self::FAILURE;
        }

        $secret = Str::random(64);
        $install = HubInstall::query()->create([
            'install_id' => Str::slug(Str::limit($name, 30, '')).'-'.Str::lower(Str::random(6)),
            'name' => $name,
            'secret' => $secret,
            'allowed_hosts' => $hosts,
        ]);
        $this->printEnv($install, $secret);

        return self::SUCCESS;
    }

    private function printEnv(HubInstall $install, string $secret): void
    {
        $this->info("Add these to {$install->name}'s .env, then run php artisan config:clear there:");
        $this->line('');
        $this->line('INTEGRATIONS_HUB_URL='.rtrim((string) config('app.url'), '/'));
        $this->line('INTEGRATIONS_HUB_INSTALL_ID='.$install->install_id);
        $this->line('INTEGRATIONS_HUB_SECRET='.$secret);
        $this->line('');
        $this->comment('The secret is shown only now. Lost it? php artisan integrations:hub-install --rotate='.$install->install_id);
    }
}
