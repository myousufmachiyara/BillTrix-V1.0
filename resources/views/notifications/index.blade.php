@extends('layouts.app')
@section('title', __('Notifications'))
@section('header-actions')
    @include('partials.push-toggle')
    <form method="POST" action="{{ route('notifications.read-all') }}">@csrf<button class="btn btn-sm btn-default"><i class="fas fa-check-double"></i> {{ __('Mark all read') }}</button></form>
@endsection
@section('content')
<x-card :body="false">
    <div class="card-body pb-0">
        <form class="row g-2 align-items-end filters">
            <div class="col-auto"><label class="form-label small mb-1">{{ __('Type') }}</label>
                <select name="kind" class="form-select form-select-sm"><option value="">{{ __('All') }}</option>
                    @foreach (\App\Notifications\Alert::KINDS as $k => [$label])<option value="{{ $k }}" @selected($kind === $k)>{{ __($label) }}</option>@endforeach</select></div>
            <div class="col-auto"><label class="form-label small mb-1">{{ __('Show') }}</label>
                <select name="show" class="form-select form-select-sm"><option value="">{{ __('All') }}</option>
                    <option value="unread" @selected(request('show') === 'unread')>{{ __('Unread') }}</option><option value="read" @selected(request('show') === 'read')>{{ __('Read') }}</option></select></div>
            <div class="col-auto"><button class="btn btn-sm btn-primary">{{ __('Filter') }}</button></div>
        </form>
    </div>
    <div class="list-group list-group-flush mt-3">
        @forelse ($notifications as $n)
            @php([$t, $b] = \App\Notifications\Alert::text($n->data))
            <a href="{{ route('notifications.open', $n->id) }}" @class(['list-group-item list-group-item-action d-flex gap-3', 'bg-light' => ! $n->read_at])>
                <i class="fas {{ \App\Notifications\Alert::icon($n->data) }} fa-lg text-{{ $n->data['level'] ?? 'info' }} mt-1"></i>
                <span class="flex-grow-1"><span @class(['d-block', 'fw-semibold' => ! $n->read_at])>{{ $t }}</span><span class="d-block small text-muted">{{ $b }}</span></span>
                <span class="small text-muted text-nowrap">{{ $n->created_at->format('d M, H:i') }}</span>
            </a>
        @empty
            <div class="list-group-item text-center text-muted py-5">{{ __('No notifications.') }}</div>
        @endforelse
    </div>
    @if ($notifications->hasPages())<div class="card-body">{{ $notifications->links() }}</div>@endif
</x-card>
@endsection
