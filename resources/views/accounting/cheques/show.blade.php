@extends('layouts.app')
@section('title', __('Cheque').' '.$cheque->cheque_no)
@section('header-actions')
    @can('audit.view')<a href="{{ route('settings.audit', ['type' => 'cheque', 'id' => $cheque->id]) }}" class="btn btn-sm btn-default" title="{{ __('History') }}"><i class="fas fa-history"></i></a>@endcan
    @if ($cheque->isOpen())@can('cheques.edit')<a href="{{ route('cheques.edit', $cheque) }}" class="btn btn-sm btn-default"><i class="fas fa-edit"></i> {{ __('Edit') }}</a>@endcan @endif
    @if (! $cheque->voucher_id && ! $cheque->reversal_id)@can('cheques.delete')<x-delete :action="route('cheques.destroy', $cheque)" label="Delete" class="btn btn-sm btn-outline-danger" />@endcan @endif
@endsection
@section('content')
<div class="row">
    <div class="col-lg-7">
        <x-card>
            <div class="d-flex flex-wrap justify-content-between gap-2 mb-3">
                <div>
                    <div class="text-muted small">{{ $cheque->isReceived() ? __('Received from') : __('Issued to') }}</div>
                    <a href="{{ route('parties.show', $cheque->party) }}" class="fs-5 fw-semibold">{{ $cheque->party->name }}</a>
                </div>
                <div class="text-end">
                    <div class="fs-4 fw-bold">{{ money($cheque->amount) }}</div>
                    @include('accounting.cheques._badge') @include('accounting.cheques._due')
                </div>
            </div>
            <dl class="row mb-0">
                <dt class="col-sm-4">{{ __('Cheque no.') }}</dt><dd class="col-sm-8">{{ $cheque->cheque_no }}</dd>
                <dt class="col-sm-4">{{ $cheque->isReceived() ? __('Drawer\'s bank') : __('Our bank') }}</dt><dd class="col-sm-8">{{ $cheque->bank_name }}</dd>
                <dt class="col-sm-4">{{ __('Cheque date') }}</dt><dd class="col-sm-8">{{ $cheque->cheque_date->format('d-m-Y') }}</dd>
                <dt class="col-sm-4">{{ __('Bank account') }}</dt><dd class="col-sm-8">{{ $cheque->bankAccount?->name ?? '—' }}</dd>
                @if ($cheque->branch)<dt class="col-sm-4">{{ __('Branch') }}</dt><dd class="col-sm-8">{{ $cheque->branch->name }}</dd>@endif
                @if ($cheque->allocations)
                    <dt class="col-sm-4">{{ __('Settles') }}</dt>
                    <dd class="col-sm-8">@foreach ($cheque->allocations as $a){{ $invoices[$a['invoice_id']] ?? '#'.$a['invoice_id'] }} ({{ money($a['amount']) }})@if (! $loop->last), @endif @endforeach</dd>
                @endif
                @if ((float) $cheque->bounce_charge)<dt class="col-sm-4">{{ __('Bounce charge') }}</dt><dd class="col-sm-8">{{ money($cheque->bounce_charge) }}</dd>@endif
                @if ($cheque->voucher)<dt class="col-sm-4">{{ __('Posted as') }}</dt><dd class="col-sm-8"><a href="{{ route('vouchers.show', [$cheque->voucher->type, $cheque->voucher]) }}">{{ $cheque->voucher->number }}</a></dd>@endif
                @if ($cheque->reversal)<dt class="col-sm-4">{{ __('Reversed by') }}</dt><dd class="col-sm-8"><a href="{{ route('vouchers.show', ['journal', $cheque->reversal]) }}">{{ $cheque->reversal->number }}</a></dd>@endif
                @if ($cheque->remarks)<dt class="col-sm-4">{{ __('Remarks') }}</dt><dd class="col-sm-8">{{ $cheque->remarks }}</dd>@endif
                <dt class="col-sm-4">{{ __('Entered by') }}</dt><dd class="col-sm-8">{{ $cheque->creator?->name }} · {{ $cheque->created_at->format('d-m-Y H:i') }}</dd>
            </dl>
            @if ($cheque->actions())
                <div class="d-flex flex-wrap gap-2 mt-3 pt-3 border-top no-print">@include('accounting.cheques._actions', ['size' => 'md'])</div>
            @endif
        </x-card>
    </div>
    <div class="col-lg-5">
        <x-card title="History" :body="false">
            <ul class="list-group list-group-flush">
                @foreach ($cheque->events as $e)
                    <li class="list-group-item">
                        <div class="d-flex justify-content-between"><span class="badge bg-{{ \App\Models\Cheque::BADGES[$e->status] ?? 'secondary' }}">{{ __(\App\Models\Cheque::STATUSES[$e->status]) }}</span><span class="small">{{ $e->date->format('d-m-Y') }}</span></div>
                        <div class="small text-muted mt-1">{{ $e->user?->name }}@if ($e->remarks) · {{ $e->remarks }}@endif</div>
                    </li>
                @endforeach
            </ul>
        </x-card>
        @if ($cheque->image_path)
            <x-card title="Cheque photo"><a href="{{ asset('storage/'.$cheque->image_path) }}" target="_blank" rel="noopener"><img src="{{ asset('storage/'.$cheque->image_path) }}" alt="{{ __('Cheque photo') }}" class="img-fluid rounded border"></a></x-card>
        @endif
    </div>
</div>
@include('accounting.cheques._action-modal')
@endsection
