@extends('layouts.admin')

@section('content')
    <x-admin.page-header title="Integrations" :breadcrumbs="['System', 'Integrations']">
        @if ($hubStatus === 'remote')
            <span class="badge badge-soft-success align-self-center"><i class="bi bi-shield-check me-1"></i> Connect Hub:
                {{ parse_url(config('integrations.hub.url'), PHP_URL_HOST) }}</span>
        @elseif ($hubStatus === 'local')
            <span class="badge badge-soft-info align-self-center"><i class="bi bi-key me-1"></i> Using this app's own provider
                keys</span>
        @else
            <span class="badge badge-soft-warning align-self-center" title="Set INTEGRATIONS_HUB_URL (see INTEGRATIONS.md)"><i
                    class="bi bi-exclamation-circle me-1"></i> One-click connect not set up: IMAP only</span>
        @endif
    </x-admin.page-header>

    <p class="text-secondary mb-2" style="max-width: 760px">Connect a mailbox once and every email to it becomes a ticket
        (Main &rsaquo; Tickets). Replies go out from the same address. For Gmail and Outlook just sign in and approve: no
        passwords or API keys are stored here.</p>
    @can('integrations.manage')
        <details class="mb-4" style="max-width: 900px">
            <summary class="small text-primary">Why the Connect Hub? How do Gmail / Outlook one-click work?</summary>
            <div class="small text-secondary mt-2">
                <p class="mb-2">Google and Microsoft only allow "Sign in and approve" for an app registered with them (client
                    ID + secret + this site's exact return address). There are three ways to provide that app:</p>
                <ul class="mb-2">
                    <li><strong>The client's own app</strong> (their Google Workspace / Microsoft 365 admin registers it, keys
                        in this site's <code>.env</code>). Best for one client: no warnings, no verification.</li>
                    <li><strong>Your own app</strong> (registered once with your personal Google / Microsoft account, keys in
                        this site's <code>.env</code>). Also works for personal Gmail / Outlook.com users.</li>
                    <li><strong>The Connect Hub</strong>: one central site (e.g. connect.example.com) holds one Google app and
                        one Microsoft app for <em>all</em> client sites. Each site only gets 3 <code>.env</code> lines; the
                        secrets and refresh tokens stay on the hub. Use it when many clients use Tickets, so you don't register
                        apps per client.</li>
                </ul>
                <p class="mb-0">Not set up yet? "Other email (IMAP)" works right away with the mailbox password or an app
                    password (cPanel, Zoho, Gmail with an app password). Microsoft 365 / Outlook.com no longer accept passwords
                    for IMAP, so they need A, B or C. Each card's <strong>How to set up</strong> button has the exact steps and
                    this site's redirect URLs. Turn the Gmail / Outlook cards on or off in Settings &rsaquo; Integrations.</p>
            </div>
        </details>
    @else
        <div class="mb-4"></div>
    @endcan

    {{-- Available services --}}
    <div class="row g-3 mb-4">
        @foreach ($providers as $key => $provider)
            @continue(!\App\Modules\Integrations\Support\Providers::enabled($key))
            @php $available = \App\Modules\Integrations\Support\Providers::available($key); @endphp
            <div class="col-md-6 col-xl-4">
                <div class="card h-100">
                    <div class="card-body d-flex flex-column">
                        <div class="d-flex align-items-center gap-3 mb-2">
                            <span class="d-inline-flex align-items-center justify-content-center rounded-3 bg-body-tertiary"
                                style="width: 44px; height: 44px"><i class="bi {{ $provider['icon'] }} fs-4"></i></span>
                            <div>
                                <h2 class="h6 fw-bold mb-0">{{ $provider['label'] }}</h2>
                                <small class="text-secondary">{{ ($integrations[$key] ?? collect())->count() }}
                                    connected</small>
                            </div>
                        </div>
                        <p class="small text-secondary flex-fill">{{ $provider['description'] }}</p>
                        @can('integrations.manage')
                            @if ($provider['oauth'])
                                @if ($available)
                                    <form method="POST" action="{{ route('admin.integrations.connect', $key) }}">@csrf
                                        <button class="btn btn-primary w-100"><i class="bi {{ $provider['icon'] }} me-1"></i>
                                            Connect {{ $provider['label'] }}</button>
                                    </form>
                                    @if ($key === 'microsoft' && $adminConsentUrl)
                                        <small class="d-block mt-2 text-secondary">Company blocks new apps? Send your IT admin
                                            the <a href="{{ $adminConsentUrl }}" target="_blank" rel="noopener">IT admin
                                                approval link</a> (one time, whole organisation).</small>
                                    @endif
                                @else
                                    <button class="btn btn-outline-secondary w-100" type="button" data-bs-toggle="collapse"
                                        data-bs-target="#setup-{{ $key }}"><i class="bi bi-gear me-1"></i> How to set
                                        up</button>
                                    <small class="d-block mt-2 text-secondary">Not set up on this site yet. Free, about 15
                                        minutes. Until then, use "Other email (IMAP)".</small>
                                @endif
                                @if ($available && $hubStatus === 'local')
                                    <a class="small d-block mt-2" data-bs-toggle="collapse" href="#setup-{{ $key }}"
                                        role="button">Setup details &amp; redirect URL</a>
                                @endif
                            @else
                                <button class="btn btn-outline-primary w-100" type="button" data-bs-toggle="collapse"
                                    data-bs-target="#imapNew"
                                    aria-expanded="{{ $errors->any() && !old('integration_id') ? 'true' : 'false' }}"><i
                                        class="bi bi-plus-lg me-1"></i> Add mailbox</button>
                            @endif
                        @endcan
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    @can('integrations.manage')
        @foreach (['google', 'microsoft'] as $key)
            @continue(!\App\Modules\Integrations\Support\Providers::enabled($key))
            <div class="collapse mb-4" id="setup-{{ $key }}">
                <div class="card">
                    <div class="card-header fw-semibold d-flex align-items-center justify-content-start gap-2"><i
                            class="bi {{ $providers[$key]['icon'] }}"></i> Set up {{ $providers[$key]['label'] }} one-click
                        connect</div>
                    <div class="card-body">@include('integrations::admin._setup', ['key' => $key])</div>
                </div>
            </div>
        @endforeach

        <div class="collapse {{ $errors->any() && !old('integration_id') ? 'show' : '' }} mb-4" id="imapNew">
            <div class="card">
                <div class="card-header fw-semibold">Add an IMAP mailbox</div>
                <div class="card-body">
                    @include('integrations::admin._imap_form', ['integration' => null])
                </div>
            </div>
        </div>
    @endcan

    @if (module_enabled('tickets') && view()->exists('tickets::admin._chat_widget_card'))
        @include('tickets::admin._chat_widget_card')
    @endif

    {{-- Connected accounts --}}
    <h2 class="h6 fw-bold text-uppercase text-secondary mb-3">Connected</h2>
    @php $all = $integrations->flatten(); @endphp
    @forelse ($all as $integration)
        <div class="card mb-3">
            <div class="card-body">
                <div class="d-flex flex-wrap gap-3 align-items-start">
                    <span
                        class="d-inline-flex align-items-center justify-content-center rounded-3 bg-body-tertiary flex-shrink-0"
                        style="width: 44px; height: 44px"><i class="bi {{ $integration->icon() }} fs-4"></i></span>
                    <div class="flex-fill min-w-0">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <span class="fw-bold">{{ $integration->name }}</span>
                            @php
                                [$color, $label] = match ($integration->status) {
                                    'connected' => ['success', 'Connected'],
                                    'reconnect' => ['danger', 'Reconnect needed'],
                                    default => ['warning', 'Error'],
                                };
                            @endphp
                            <span class="badge badge-soft-{{ $color }}">{{ $label }}</span>
                            @unless ($integration->setting('tickets', true))
                                <span class="badge badge-soft-secondary">Tickets off</span>
                            @endunless
                        </div>
                        <div class="small text-secondary">
                            {{ $integration->label() }} · {{ $integration->account }}
                            ·
                            {{ $integration->last_sync_at ? 'checked ' . $integration->last_sync_at->diffForHumans() : 'not checked yet' }}
                            @if ($integration->connectedBy)
                                · connected by {{ $integration->connectedBy->name }}
                            @endif
                        </div>
                        @if ($integration->last_error)
                            <div
                                class="alert alert-{{ $integration->status === 'reconnect' ? 'danger' : 'warning' }} small py-2 px-3 mt-2 mb-0">
                                {{ $integration->last_error }}</div>
                        @endif
                    </div>
                    @can('integrations.manage')
                        <div class="d-flex flex-wrap gap-2">
                            <form method="POST" action="{{ route('admin.integrations.test', $integration) }}">@csrf<button
                                    class="btn btn-sm btn-outline-secondary"><i class="bi bi-activity"></i> Test</button></form>
                            @if (module_enabled('tickets'))
                                <form method="POST" action="{{ route('admin.integrations.sync', $integration) }}">@csrf<button
                                        class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-repeat"></i> Fetch
                                        now</button></form>
                            @endif
                            @if ($integration->isOAuth())
                                <form method="POST"
                                    action="{{ route('admin.integrations.connect', [$integration->provider, 'reconnect' => $integration->id]) }}">
                                    @csrf<button
                                        class="btn btn-sm {{ $integration->status === 'reconnect' ? 'btn-danger' : 'btn-outline-secondary' }}"><i
                                            class="bi bi-arrow-clockwise"></i> Reconnect</button></form>
                            @else
                                <button
                                    class="btn btn-sm {{ $integration->status === 'reconnect' ? 'btn-danger' : 'btn-outline-secondary' }}"
                                    type="button" data-bs-toggle="collapse"
                                    data-bs-target="#imapEdit{{ $integration->id }}"><i class="bi bi-pencil"></i> Mailbox
                                    settings</button>
                            @endif
                            <x-admin.delete-button :action="route('admin.integrations.destroy', $integration)" confirm="Disconnect {{ $integration->name }}?"
                                body="New emails stop arriving. Existing tickets are kept." button="Disconnect"
                                label="Disconnect" />
                        </div>
                    @endcan
                </div>

                @can('integrations.manage')
                    <form method="POST" action="{{ route('admin.integrations.update', $integration) }}"
                        class="row g-2 align-items-end mt-2 pt-3 border-top">
                        @csrf @method('PATCH')
                        <div class="col-md-4"><label class="form-label small mb-1"
                                for="n{{ $integration->id }}">Name</label><input id="n{{ $integration->id }}"
                                name="name" class="form-control form-control-sm" value="{{ $integration->name }}"
                                required maxlength="100"></div>
                        <div class="col-md-4"><label class="form-label small mb-1" for="a{{ $integration->id }}">New tickets
                                go to</label>
                            @php $assignTo = (string) $integration->setting('assign_to'); @endphp
                            <select id="a{{ $integration->id }}" name="assign_to" class="form-select form-select-sm">
                                <option value="">Nobody (unassigned, everyone is notified)</option>
                                @if ($ticketRoles->isNotEmpty())
                                    <optgroup label="Share between a role (fewest open tickets first)">
                                        @foreach ($ticketRoles as $role)
                                            <option value="role:{{ $role->name }}" @selected($assignTo === 'role:' . $role->name)>Role:
                                                {{ \Illuminate\Support\Str::headline($role->name) }}
                                                ({{ \App\Modules\Tickets\Support\TicketAssigner::roleMembers($role->name)->count() }}
                                                people)</option>
                                        @endforeach
                                    </optgroup>
                                @endif
                                <optgroup label="One person">
                                    @foreach ($staff as $user)
                                        <option value="{{ $user->id }}" @selected($assignTo === (string) $user->id)>{{ $user->name }}
                                        </option>
                                    @endforeach
                                </optgroup>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <div class="form-check form-switch mb-1"><input type="hidden" name="tickets"
                                    value="0"><input class="form-check-input" type="checkbox" role="switch"
                                    name="tickets" value="1" id="t{{ $integration->id }}"
                                    @checked($integration->setting('tickets', true))><label class="form-check-label small"
                                    for="t{{ $integration->id }}">Create tickets</label></div>
                        </div>
                        <div class="col-md-2 text-end"><button class="btn btn-sm btn-primary">Save</button></div>
                    </form>
                    @if ($integration->provider === 'imap')
                        <div class="collapse {{ (int) old('integration_id') === $integration->id ? 'show' : '' }} mt-3"
                            id="imapEdit{{ $integration->id }}">
                            @include('integrations::admin._imap_form', ['integration' => $integration])
                        </div>
                    @endif
                @endcan
            </div>
        </div>
    @empty
        <x-admin.empty icon="bi-plug"
            message="Nothing connected yet. Connect a mailbox above to start receiving tickets." />
    @endforelse
@endsection
