@extends('layouts.app')
@section('title', __('Day close'))
@section('content')
@php
    $n = fn ($v) => $v == 0 ? '—' : number_format($v, 2);
    $suggest = optional(collect($days)->first(fn ($d) => $d->date->lt(today())))->date ?? ($days ? $days[0]->date : today());
@endphp
<div class="row">
    <div class="col-lg-4 order-lg-2">
        <x-card title="Close the books">
            <p class="mb-2">{{ __('Books closed up to') }}:
                <strong>{{ $closed ? $closed->format('d-m-Y') : __('Not closed yet') }}</strong></p>
            <p class="small text-muted">{{ __('Check each day, then close. Entries on or before the closed day can no longer be added, changed or deleted by anyone — like a signed day book.') }}</p>
            @if ($openSessions->isNotEmpty())
                <div class="alert alert-warning small py-2"><i class="fas fa-cash-register"></i> {{ __('Registers still open') }}:
                    @foreach ($openSessions as $s){{ $s->user?->name }} ({{ $s->opened_at->format('d-m H:i') }})@if (! $loop->last), @endif @endforeach
                </div>
            @endif
            <form method="POST" action="{{ route('books.close') }}" class="row" onsubmit="return confirm(@js(__('Close the books up to this day? Only the owner can reopen them.')))">
                @csrf
                <x-input name="through" label="Close up to and including" type="date" :value="old('through', $suggest->toDateString())" :max="today()->toDateString()" col="col-12" required />
                <div class="col-12"><button class="btn btn-primary w-100"><i class="fas fa-lock"></i> {{ __('Close books') }}</button></div>
            </form>
        </x-card>
        @if ($closed)
            @can('books.reopen')
            <x-card title="Reopen">
                <form method="POST" action="{{ route('books.reopen') }}" class="row" onsubmit="return confirm(@js(__('Reopen the books from this day? Staff will be able to change those entries again.')))">
                    @csrf
                    <x-input name="from" label="Reopen from" type="date" :value="old('from', $closed->toDateString())" :max="$closed->toDateString()" col="col-12" required />
                    <x-input name="reason" label="Reason" :value="old('reason')" col="col-12" required help="Saved in the audit trail." />
                    <div class="col-12"><button class="btn btn-default w-100"><i class="fas fa-lock-open"></i> {{ __('Reopen') }}</button></div>
                </form>
            </x-card>
            @endcan
        @endif
        <x-card title="Back-dated entries">
            <p class="small mb-0">
                @if ($backdate === null)
                    {{ __('Staff can enter any past date that is still open.') }}
                @else
                    {{ __('Staff can enter or change entries up to :n days back. Owners, managers and accountants can go further, down to the closed day.', ['n' => $backdate]) }}
                @endif
                @can('settings.manage')<a href="{{ route('settings.business') }}#books">{{ __('Change setting') }}</a>@endcan
            </p>
        </x-card>
    </div>
    <div class="col-lg-8 order-lg-1">
        <x-card title="Open days" :body="false">
            @if ($older)
                <div class="alert alert-info small m-2">{{ __(':n older open days are not listed. Closing a later day closes them too.', ['n' => $older]) }}</div>
            @endif
            @if (! $days)
                <p class="text-muted p-3 mb-0">{{ __('Every day is closed.') }}</p>
            @else
            <div class="table-responsive">
                <table class="table table-sm table-hover mb-0">
                    <thead><tr>
                        <th>{{ __('Date') }}</th><th class="text-end">{{ __('Sales') }}</th><th class="text-end d-none d-md-table-cell">{{ __('Returns') }}</th>
                        <th class="text-end d-none d-md-table-cell">{{ __('Purchases') }}</th><th class="text-end d-none d-sm-table-cell">{{ __('Received') }}</th>
                        <th class="text-end d-none d-sm-table-cell">{{ __('Paid') }}</th><th class="text-end">{{ __('Cash in hand') }}</th><th class="text-end d-none d-md-table-cell">{{ __('Entries') }}</th><th></th>
                    </tr></thead>
                    <tbody>
                    @foreach ($days as $d)
                        <tr @class(['text-muted' => ! $d->entries])>
                            <td class="text-nowrap">{{ $d->date->format('D d-m') }}</td>
                            <td class="text-end">{{ $n($d->sales) }}@if ($d->bills)<div class="small text-muted">{{ trans_choice(':count bill|:count bills', $d->bills) }}</div>@endif</td>
                            <td class="text-end d-none d-md-table-cell">{{ $n($d->returns) }}</td>
                            <td class="text-end d-none d-md-table-cell">{{ $n($d->purchases) }}</td>
                            <td class="text-end d-none d-sm-table-cell">{{ $n($d->receipts) }}</td>
                            <td class="text-end d-none d-sm-table-cell">{{ $n($d->payments) }}</td>
                            <td class="text-end">{{ number_format($d->cash, 2) }}</td>
                            <td class="text-end d-none d-md-table-cell">{{ $d->entries }}</td>
                            <td class="text-end text-nowrap">@can('reports.accounts')<a href="{{ route('reports.day-book', ['from' => $d->date->toDateString(), 'to' => $d->date->toDateString()]) }}" class="btn btn-xs btn-default" title="{{ __('Day book') }}"><i class="fas fa-book"></i></a>@endcan</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @endif
        </x-card>
    </div>
</div>
@endsection
