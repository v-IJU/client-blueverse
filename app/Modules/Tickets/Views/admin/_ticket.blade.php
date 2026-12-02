@php use App\Modules\Tickets\Models\Ticket; @endphp
<div class="p-4 border-bottom">
    <div class="d-flex flex-wrap justify-content-between gap-3">
        <div class="min-w-0">
            <div class="small text-secondary mb-1">{{ $ticket->reference() }} · {{ $ticket->channel === 'email' ? 'Email' : 'Created by staff' }}@if ($ticket->integration) · via {{ $ticket->integration->account }}@endif</div>
            <h2 class="h5 fw-bold mb-1">{{ $ticket->subject }}</h2>
            <div class="small text-secondary">
                {{ $ticket->requester_name ?: 'Customer' }} · <a href="mailto:{{ $ticket->requester_email }}">{{ $ticket->requester_email }}</a>
                @if ($ticket->requester_phone) · <a href="tel:{{ $ticket->requester_phone }}">{{ $ticket->requester_phone }}</a>@endif
                · opened {{ $ticket->created_at->diffForHumans() }}
                @if ($ticket->first_response_at) · first reply after {{ $ticket->created_at->diffForHumans($ticket->first_response_at, true) }}@endif
            </div>
        </div>
        @can('tickets.delete')
            <div><x-admin.delete-button :action="route('admin.tickets.destroy', $ticket)" confirm="Delete {{ $ticket->reference() }}?" body="The conversation and its attachments are deleted." label="Delete" /></div>
        @endcan
    </div>

    @can('tickets.manage')
        <form method="POST" action="{{ route('admin.tickets.update', $ticket) }}" class="row g-2 mt-2" data-auto-submit>
            @csrf @method('PATCH')
            <div class="col-sm-4"><label class="form-label small mb-1" for="tStatus">Status</label>
                <select id="tStatus" name="status" class="form-select form-select-sm">@foreach (Ticket::STATUSES as $k => $l)<option value="{{ $k }}" @selected($ticket->status === $k)>{{ $l }}</option>@endforeach</select></div>
            <div class="col-sm-4"><label class="form-label small mb-1" for="tPriority">Priority</label>
                <select id="tPriority" name="priority" class="form-select form-select-sm">@foreach (Ticket::PRIORITIES as $k => $l)<option value="{{ $k }}" @selected($ticket->priority === $k)>{{ $l }}</option>@endforeach</select></div>
            <div class="col-sm-4"><label class="form-label small mb-1" for="tAssignee">Assigned to</label>
                <select id="tAssignee" name="assigned_to" class="form-select form-select-sm"><option value="">Unassigned</option>@foreach ($staff as $user)<option value="{{ $user->id }}" @selected($ticket->assigned_to === $user->id)>{{ $user->name }}{{ $user->id === auth()->id() ? ' (me)' : '' }}</option>@endforeach</select></div>
            <noscript><div class="col-12"><button class="btn btn-sm btn-outline-secondary">Update</button></div></noscript>
        </form>
    @else
        <div class="mt-2 d-flex gap-2"><span class="badge badge-soft-{{ $ticket->statusColor() }}">{{ Ticket::STATUSES[$ticket->status] }}</span><span class="badge badge-soft-{{ $ticket->priorityColor() }}">{{ Ticket::PRIORITIES[$ticket->priority] }}</span><span class="badge badge-soft-secondary">{{ $ticket->assignee?->name ?? 'Unassigned' }}</span></div>
    @endcan
</div>

<div class="p-4 flex-fill d-flex flex-column gap-3 bg-body-tertiary" style="max-height: 70vh; overflow-y: auto" data-scroll-bottom>
    @foreach ($ticket->messages as $message)
        @if ($message->type === 'event')
            <div class="text-center small text-secondary"><i class="bi bi-arrow-left-right me-1"></i>{{ $message->body_text }} · {{ $message->created_at->diffForHumans() }}</div>
            @continue
        @endif
        @php
            $style = match ($message->type) {
                'customer' => 'bg-body border',
                'note' => 'border border-warning-subtle bg-warning-subtle',
                'auto' => 'border border-dashed bg-body text-secondary',
                default => 'border border-primary-subtle bg-primary-subtle',
            };
        @endphp
        <div @class(['rounded-3 p-3', $style, 'ms-lg-5' => $message->type !== 'customer'])>
            <div class="d-flex justify-content-between gap-2 small mb-2">
                <span class="fw-semibold">
                    @if ($message->type === 'note')<i class="bi bi-lock-fill text-warning me-1" title="Internal note"></i>@endif
                    {{ $message->authorName() }}
                    @if ($message->type === 'customer' && $message->from_name)<span class="fw-normal text-secondary">&lt;{{ $message->from_email }}&gt;</span>@endif
                    @if ($message->type === 'note')<span class="fw-normal text-secondary"> · internal note</span>@endif
                </span>
                <span class="text-secondary text-nowrap" title="{{ $message->created_at->format('d M Y, H:i') }}">{{ $message->created_at->diffForHumans() }}</span>
            </div>
            @if ($message->cc)<div class="small text-secondary mb-2">Cc: {{ implode(', ', $message->cc) }}</div>@endif
            <div class="ticket-body text-break" style="line-height: 1.65">{!! $message->body_html !!}</div>
            @if ($message->quoted_html)
                <details class="mt-2"><summary class="small text-secondary">Show earlier message</summary><div class="ticket-body text-secondary border-start ps-3 mt-2 small">{!! $message->quoted_html !!}</div></details>
            @endif
            @if ($message->attachments->isNotEmpty())
                <div class="d-flex flex-wrap gap-2 mt-3">
                    @foreach ($message->attachments as $file)
                        @continue($file->content_id && str_contains((string) $message->body_html, route('admin.tickets.attachment', $file)))
                        <a href="{{ route('admin.tickets.attachment', $file) }}" class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener"><i class="bi {{ $file->isImage() ? 'bi-image' : 'bi-paperclip' }} me-1"></i>{{ \Illuminate\Support\Str::limit($file->name, 40) }} <span class="text-secondary">({{ $file->humanSize() }})</span></a>
                    @endforeach
                </div>
            @endif
            @if ($message->isEmailed())
                <div class="small mt-2">
                    @if ($message->delivery_status === 'sent')<span class="text-success"><i class="bi bi-check2-all"></i> Sent {{ $message->sent_at?->diffForHumans() }}</span>
                    @elseif ($message->delivery_status === 'failed')
                        <span class="text-danger"><i class="bi bi-exclamation-triangle"></i> Not sent: {{ \Illuminate\Support\Str::limit((string) $message->delivery_error, 160) }}</span>
                        @can('tickets.reply')<form method="POST" action="{{ route('admin.tickets.retry', [$ticket, $message]) }}" class="d-inline">@csrf<button class="btn btn-link btn-sm p-0 ms-2">Try again</button></form>@endcan
                    @else<span class="text-secondary"><i class="bi bi-clock"></i> Sending…</span>@endif
                </div>
            @endif
        </div>
    @endforeach
</div>

@can('tickets.reply')
    <div class="border-top p-3">
        <ul class="nav nav-tabs-soft mb-3" role="tablist">
            <li class="nav-item"><button class="nav-link py-1 active" data-bs-toggle="tab" data-bs-target="#replyPane" type="button" role="tab"><i class="bi bi-reply me-1"></i> Reply to customer</button></li>
            <li class="nav-item"><button class="nav-link py-1" data-bs-toggle="tab" data-bs-target="#notePane" type="button" role="tab"><i class="bi bi-lock me-1"></i> Internal note</button></li>
        </ul>
        <div class="tab-content">
            <div class="tab-pane fade show active" id="replyPane" role="tabpanel">
                <form method="POST" action="{{ route('admin.tickets.reply', [$ticket] + request()->only('tab', 'q')) }}" enctype="multipart/form-data" class="d-flex flex-column gap-2">
                    @csrf
                    <div class="small text-secondary">To {{ $ticket->requester_email }} from {{ $ticket->integration?->account ?? config('mail.from.address') }}@if (! $ticket->integration) <span class="text-warning">(no mailbox: sent with the site's normal email)</span>@endif</div>
                    <x-admin.form.editor name="body" required />
                    <div class="row g-2 align-items-end">
                        <div class="col-md-5"><input name="cc" class="form-control form-control-sm" placeholder="Cc (optional, comma separated)" value="{{ old('cc') }}"></div>
                        <div class="col-md-4"><input type="file" name="attachments[]" multiple class="form-control form-control-sm" aria-label="Attachments"></div>
                        <div class="col-md-3"><select name="status" class="form-select form-select-sm" aria-label="Status after sending">
                            <option value="pending" selected>Send, waiting on customer</option><option value="resolved">Send and resolve</option><option value="open">Send, keep open</option>
                        </select></div>
                    </div>
                    @error('attachments.*')<div class="text-danger small">{{ $message }}</div>@enderror
                    <div class="text-end"><button class="btn btn-primary"><i class="bi bi-send me-1"></i> Send reply</button></div>
                </form>
            </div>
            <div class="tab-pane fade" id="notePane" role="tabpanel">
                <form method="POST" action="{{ route('admin.tickets.note', [$ticket] + request()->only('tab', 'q')) }}" class="d-flex flex-column gap-2">
                    @csrf
                    <x-admin.form.textarea name="note" rows="3" placeholder="Only your team sees this. The customer never gets it." required />
                    <div class="text-end"><button class="btn btn-warning"><i class="bi bi-lock me-1"></i> Add note</button></div>
                </form>
            </div>
        </div>
    </div>
@endcan

@if ($history->isNotEmpty())
    <div class="border-top p-3 small">
        <div class="text-secondary mb-1">Other tickets from {{ $ticket->requester_email }}</div>
        @foreach ($history as $old)
            <a href="{{ route('admin.tickets.show', $old) }}" class="d-block text-truncate">{{ $old->reference() }} · {{ $old->subject }} <span class="text-secondary">({{ \App\Modules\Tickets\Models\Ticket::STATUSES[$old->status] ?? $old->status }})</span></a>
        @endforeach
    </div>
@endif
