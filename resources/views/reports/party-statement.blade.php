@extends('layouts.app')
@section('title', __('Statement of Account'))
@section('content')
<form class="row g-2 align-items-end mb-3 filters no-print">
    <div class="col-md-4"><label class="form-label small mb-1">{{ __('Customer / supplier') }}</label><x-party-select :party="$party" class="form-select-sm" /></div>
    <x-date-range :from="$from" :to="$to" />
    <div class="col-auto"><button class="btn btn-sm btn-primary">{{ __('Show') }}</button> <button type="button" onclick="window.print()" class="btn btn-sm btn-default"><i class="fas fa-print"></i></button> <a href="{{ request()->fullUrlWithQuery(['export' => 'xlsx']) }}" class="btn btn-sm btn-default" title="{{ __('Excel') }}"><i class="fas fa-file-excel text-success"></i></a></div>
</form>
@if ($data)
    <div class="d-none d-print-block mb-3">
        <div class="d-flex justify-content-between">
            <div><h3 class="mb-0">{{ $business->name }}</h3><div>{{ $business->address }}</div><div>{{ $business->phone }}</div></div>
            <div class="text-end"><h4 class="mb-0">{{ __('STATEMENT OF ACCOUNT') }}</h4><div>{{ \Carbon\Carbon::parse($from)->format('d M Y') }} – {{ \Carbon\Carbon::parse($to)->format('d M Y') }}</div></div>
        </div>
        <div class="mt-2"><strong>{{ $party->name }}</strong> {{ $party->address }} {{ $party->city }} {{ $party->phone }}</div>
    </div>
    <div class="row mb-3 no-print">
        @foreach ([['Opening', $data['opening']], ['Debits', $data['debit']], ['Credits', $data['credit']], ['Closing', $data['closing']]] as [$l, $v])
            <div class="col-6 col-md-3"><div class="card stat-card"><div class="card-body py-2"><div class="stat-label">{{ $l }}</div><div class="stat-value fs-5">{{ in_array($l, ['Opening', 'Closing']) ? drcr($v) : money($v) }}</div></div></div></div>
        @endforeach
    </div>
    @include('reports._ledger-table')
    @if ($chequesInHand->isNotEmpty())
        {{-- Memo only: open post-dated cheques are not in the balance until they clear. --}}
        <div class="border rounded p-2 mb-3 small">
            @foreach ($chequesInHand->groupBy('direction') as $dir => $list)
                <div class="d-flex justify-content-between fw-semibold"><span>{{ $dir === 'received' ? __('Cheques in hand (not yet cleared)') : __('Cheques issued (not yet cleared)') }}</span><span>{{ money($list->sum('amount')) }}</span></div>
                @foreach ($list as $c)
                    <div class="d-flex justify-content-between text-muted"><span>{{ $c->cheque_date->format('d-m-Y') }} · {{ $c->bank_name }} #{{ $c->cheque_no }}</span><span>{{ money($c->amount) }}</span></div>
                @endforeach
            @endforeach
            <div class="text-muted mt-1">{{ __('Memo only: these are not included in the balance above until they clear.') }}</div>
        </div>
    @endif
    <p class="small text-muted">Dr balance = amount owed to {{ $business->name }}; Cr balance = amount owed by {{ $business->name }}.</p>
@else
    <x-card><p class="text-muted mb-0">{{ __('Choose a customer or supplier.') }}</p></x-card>
@endif
@endsection
