{{-- Notification bell for the top bar: unread count, the latest 10, and a link to all. --}}
@php
    $bellUser = auth()->user();
    $bellUnread = $bellUser->unreadNotifications()->count();
    $bellLatest = $bellUser->notifications()->limit(10)->get();
@endphp
<div class="dropdown bt-bell">
    <button type="button" class="btn btn-sm btn-light position-relative" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false"
        aria-label="{{ __('Notifications') }}{{ $bellUnread ? ' ('.$bellUnread.' '.__('unread').')' : '' }}" title="{{ __('Notifications') }}">
        <i class="fas fa-bell"></i>
        @if ($bellUnread)<span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" data-unread>{{ $bellUnread > 99 ? '99+' : $bellUnread }}</span>@endif
    </button>
    <div class="dropdown-menu dropdown-menu-end p-0 shadow" style="width: min(360px, 92vw)">
        <div class="d-flex justify-content-between align-items-center px-3 py-2 border-bottom">
            <strong>{{ __('Notifications') }}</strong>
            @if ($bellUnread)
                <form method="POST" action="{{ route('notifications.read-all') }}">@csrf<button class="btn btn-link btn-sm p-0">{{ __('Mark all read') }}</button></form>
            @endif
        </div>
        <div style="max-height: 60vh; overflow-y: auto">
            @forelse ($bellLatest as $n)
                @php [$t, $b] = \App\Notifications\Alert::text($n->data); @endphp
                <a href="{{ route('notifications.open', $n->id) }}" @class(['d-flex gap-2 px-3 py-2 border-bottom text-decoration-none text-body', 'bg-light' => ! $n->read_at])>
                    <i class="fas {{ \App\Notifications\Alert::icon($n->data) }} text-{{ $n->data['level'] ?? 'info' }} mt-1"></i>
                    <span class="flex-grow-1 small"><span @class(['d-block', 'fw-semibold' => ! $n->read_at])>{{ $t }}</span><span class="d-block text-muted">{{ $b }}</span>
                        <span class="d-block text-muted" style="font-size: 11px">{{ $n->created_at->diffForHumans() }}</span></span>
                </a>
            @empty
                <div class="px-3 py-4 text-center text-muted small">{{ __('No notifications yet.') }}</div>
            @endforelse
        </div>
        <div class="d-flex justify-content-between align-items-center px-3 py-2">
            <a href="{{ route('notifications.index') }}" class="small">{{ __('View all') }}</a>
            @include('partials.push-toggle', ['compact' => true])
        </div>
    </div>
</div>
