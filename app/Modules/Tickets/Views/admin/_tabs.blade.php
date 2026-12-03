{{-- Ticket list tabs with counts (also sent by the live refresh). --}}
                    <ul class="nav nav-tabs-soft flex-nowrap overflow-auto">
                        @foreach (\App\Modules\Tickets\Controllers\Admin\TicketController::TABS as $key => $label)
                            <li class="nav-item"><a href="{{ route('admin.tickets.index', ['tab' => $key]) }}" class="nav-link py-1 text-nowrap {{ $tab === $key ? 'active' : '' }}">{{ $label }} @if ($counts[$key] !== null)<span class="badge badge-soft-secondary">{{ $counts[$key] }}</span>@endif</a></li>
                        @endforeach
                    </ul>
