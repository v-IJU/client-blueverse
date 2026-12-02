@extends('layouts.admin')

@section('content')
    <x-admin.page-header title="Tickets" :breadcrumbs="['Main', 'Tickets']">
        @can('integrations.view')<a href="{{ route('admin.integrations.index') }}" class="btn btn-outline-secondary"><i class="bi bi-plug me-1"></i> Mailboxes</a>@endcan
        @can('tickets.manage')<a href="{{ route('admin.tickets.create') }}" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i> New ticket</a>@endcan
    </x-admin.page-header>

    <div class="card overflow-hidden">
        <div class="row g-0" style="min-height: 640px">
            {{-- List --}}
            <div class="col-lg-5 col-xl-4 border-end d-flex flex-column">
                <div class="p-3 border-bottom d-flex flex-column gap-2">
                    <ul class="nav nav-tabs-soft flex-nowrap overflow-auto">
                        @foreach (\App\Modules\Tickets\Controllers\Admin\TicketController::TABS as $key => $label)
                            <li class="nav-item"><a href="{{ route('admin.tickets.index', ['tab' => $key]) }}" class="nav-link py-1 text-nowrap {{ $tab === $key ? 'active' : '' }}">{{ $label }} @if ($counts[$key] !== null)<span class="badge badge-soft-secondary">{{ $counts[$key] }}</span>@endif</a></li>
                        @endforeach
                    </ul>
                    <form method="GET">
                        <input type="hidden" name="tab" value="{{ $tab }}">
                        <x-admin.search placeholder="Search subject, email or number…" />
                    </form>
                </div>
                <div class="list-group list-group-flush flex-fill">
                    @forelse ($tickets as $ticket)
                        <a href="{{ route('admin.tickets.show', [$ticket, 'tab' => $tab, 'q' => request('q')]) }}" @class(['list-group-item list-group-item-action py-3', 'bg-primary-subtle' => $selected?->is($ticket)])>
                            <div class="d-flex justify-content-between gap-2">
                                <span @class(['text-truncate', 'fw-bold' => $ticket->is_unread])>{{ $ticket->requester_name ?: $ticket->requester_email }}</span>
                                <small class="text-secondary text-nowrap">{{ $ticket->last_activity_at?->diffForHumans(short: true) }}</small>
                            </div>
                            <div @class(['small text-truncate', 'fw-semibold' => $ticket->is_unread])>
                                @if ($ticket->is_unread)<span class="badge bg-primary rounded-pill me-1" style="font-size: .6rem">NEW</span>@endif
                                {{ $ticket->subject }}
                            </div>
                            <div class="d-flex align-items-center gap-2 mt-1 small">
                                <span class="text-secondary"><i class="bi {{ $ticket->channelIcon() }}" title="{{ $ticket->channelLabel() }}"></i> {{ $ticket->reference() }}</span>
                                @if ($ticket->visitorOnline())<span class="badge badge-soft-success" title="Visitor is in the chat now"><i class="bi bi-circle-fill" style="font-size: .45rem"></i> Live</span>@endif
                                <span class="badge badge-soft-{{ $ticket->statusColor() }}">{{ \App\Modules\Tickets\Models\Ticket::STATUSES[$ticket->status] ?? $ticket->status }}</span>
                                @if (in_array($ticket->priority, ['high', 'urgent'], true))<span class="badge badge-soft-{{ $ticket->priorityColor() }}">{{ ucfirst($ticket->priority) }}</span>@endif
                                <span class="ms-auto text-secondary text-truncate">{{ $ticket->assignee?->name ?? 'Unassigned' }}</span>
                            </div>
                        </a>
                    @empty
                        <x-admin.empty icon="bi-ticket-detailed" :message="$tab === 'open' ? 'No open tickets. Nice!' : 'No tickets here.'" />
                    @endforelse
                </div>
                @if ($tickets->hasPages())<div class="p-2 border-top">{{ $tickets->links() }}</div>@endif
            </div>

            {{-- Conversation --}}
            <div class="col-lg-7 col-xl-8 d-flex flex-column">
                @if ($selected)
                    @include('tickets::admin._ticket', ['ticket' => $selected])
                @else
                    <div class="m-auto text-center text-secondary p-5">
                        <i class="bi bi-ticket-detailed fs-1 d-block mb-2 opacity-50"></i>
                        Select a ticket to read and reply.
                        @if (\App\Modules\Integrations\Models\Integration::query()->count() === 0)
                            <div class="mt-3 small">No mailbox connected yet. @can('integrations.manage')<a href="{{ route('admin.integrations.index') }}">Connect Gmail, Outlook or IMAP</a>@endcan</div>
                        @endif
                    </div>
                @endif
            </div>
        </div>
    </div>
@endsection
