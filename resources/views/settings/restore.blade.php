@extends('layouts.app')
@section('title', __('Restore from a backup'))
@section('content')
<div class="row"><div class="col-lg-7">
<x-card>
    <div class="alert alert-warning"><i class="fas fa-exclamation-triangle"></i> {{ __('Everything :name has in BillTrix now will be replaced by this backup. A copy of the current data is saved first.', ['name' => $business->name]) }}</div>
    <dl class="row">
        <dt class="col-sm-5">{{ __('Backup of') }}</dt><dd class="col-sm-7">{{ $summary['business'] }}</dd>
        <dt class="col-sm-5">{{ __('Made on') }}</dt><dd class="col-sm-7">{{ $summary['created_at'] ? \Illuminate\Support\Carbon::parse($summary['created_at'])->format('d M Y, H:i') : '—' }}</dd>
        <dt class="col-sm-5">{{ __('Latest invoice in it') }}</dt><dd class="col-sm-7">{{ $summary['latest'] ? \Illuminate\Support\Carbon::parse($summary['latest'])->format('d M Y') : '—' }}</dd>
        @foreach ($summary['counts'] as $label => $n)<dt class="col-sm-5">{{ __($label) }}</dt><dd class="col-sm-7">{{ number_format($n) }}</dd>@endforeach
    </dl>
    @unless ($summary['checked_version'])
        <p class="small text-muted">{{ __('This backup was made before version checks were added; fields are matched by name.') }}</p>
    @endunless
    <form method="POST" action="{{ route('settings.backup.restore', $token) }}" class="row" autocomplete="off" onsubmit="return confirm(@js(__('Replace all current data with this backup?')))">
        @csrf
        <x-input name="business_name" label="Type the business name to confirm" :placeholder="$business->name" required col="col-md-6" />
        <x-input name="password" label="Your password" type="password" required autocomplete="current-password" col="col-md-6" />
        <div class="col-12 text-end">
            <a href="{{ route('settings.backup') }}" class="btn btn-default">{{ __('Cancel') }}</a>
            <button class="btn btn-danger"><i class="fas fa-undo"></i> {{ __('Restore this backup') }}</button>
        </div>
    </form>
</x-card>
</div></div>
@endsection
