@extends('layouts.app')
@section('title', __('Import Center'))
@section('content')
@php $b = \App\Support\Tenant::business(); @endphp
<x-card>
    <p class="mb-1"><strong>{{ __('Move your business in from Excel.') }}</strong>
        {{ __('Work down the list: download each template, fill it (or paste from your old software), upload it, check the preview and import. Every file is checked in full first — nothing is saved until all its rows are clean.') }}</p>
    <p class="small text-muted mb-0">{{ __('Tip: the Instructions sheet in each template explains every column, and the Valid values sheet lists the units, warehouses and accounts BillTrix already has.') }}</p>
</x-card>
@php
    $ready = [
        [__('Business profile'), $b->phone && $b->address, route('settings.business'), 'settings.manage'],
        [__('Logo for invoices'), (bool) $b->logo_path, route('settings.business'), 'settings.manage'],
        [__('Staff logins'), \App\Models\User::count() > 1, route('settings.users.index'), 'users.view'],
        [__('Items'), \App\Models\Product::exists(), route('imports.show', 'products'), 'imports.products'],
        [__('Customers & suppliers'), \App\Models\Party::where('is_walk_in', false)->exists(), route('imports.show', 'parties'), 'imports.parties'],
        [__('Opening stock'), \App\Models\StockMovement::where('type', 'opening')->exists(), route('imports.show', 'opening-stock'), 'imports.opening'],
        [__('Cash & bank balances'), \App\Models\JournalEntry::where('type', 'opening')->whereNull('source_type')->exists(), route('imports.show', 'opening-balances'), 'imports.opening'],
    ];
    $done = collect($ready)->where(1, true)->count();
@endphp
<x-card>
    <div class="d-flex justify-content-between align-items-center mb-2">
        <strong>{{ __('Go-live checklist') }}</strong><span class="small text-muted">{{ $done }} / {{ count($ready) }}</span>
    </div>
    <div class="progress mb-3" style="height: 6px"><div class="progress-bar bg-success" style="width: {{ round($done / count($ready) * 100) }}%"></div></div>
    <div class="d-flex flex-wrap gap-2">
        @foreach ($ready as [$label, $ok, $url, $perm])
            @can($perm)
                <a href="{{ $url }}" @class(['btn btn-sm', 'btn-outline-success' => $ok, 'btn-default' => ! $ok])><i @class(['fas', 'fa-check-circle' => $ok, 'fa-circle text-muted' => ! $ok])></i> {{ $label }}</a>
            @else
                <span @class(['btn btn-sm disabled', 'btn-outline-success' => $ok, 'btn-default' => ! $ok])><i @class(['fas', 'fa-check-circle' => $ok, 'fa-circle' => ! $ok])></i> {{ $label }}</span>
            @endcan
        @endforeach
    </div>
</x-card>
@foreach ($steps as $step => $importers)
    @php $visible = collect($importers)->filter(fn ($i) => auth()->user()->can($i->permission())); @endphp
    @continue($visible->isEmpty())
    <h2 class="h6 text-uppercase text-muted mt-3 mb-2">{{ $loop->iteration }}. {{ __($step) }}</h2>
    <div class="row g-3">
        @foreach ($visible as $key => $i)
            @php
                $feature = $i->feature();
                $locked = $feature && ! $b->planAllows($feature);
                $off = $feature && ! $locked && ! $b->feature($feature);
                $n = $i->available() ? $i->existing() : null;
            @endphp
            <div class="col-md-6 col-xl-4">
                <div @class(['card h-100', 'opacity-75' => $locked || $off])>
                    <div class="card-body d-flex flex-column">
                        <div class="d-flex justify-content-between align-items-start gap-2">
                            <h3 class="h6 mb-1">{{ __($i->title()) }}</h3>
                            @if ($locked)
                                <span class="badge bg-warning text-dark">{{ $b->planLabel($b::planFor($feature)) }}</span>
                            @elseif ($n)
                                <span class="badge bg-success" title="{{ __('Already in BillTrix') }}"><i class="fas fa-check"></i> {{ number_format($n) }}</span>
                            @endif
                        </div>
                        <p class="small text-muted flex-grow-1">{{ __($i->description()) }}</p>
                        @if ($locked)
                            <p class="small mb-0">{{ __('Part of the :plan plan. Contact BillTrix to upgrade.', ['plan' => $b->planLabel($b::planFor($feature))]) }}</p>
                        @elseif ($off)
                            <p class="small mb-0">{{ __('Switch on ":f" in Business & Features to use this.', ['f' => __(\App\Http\Controllers\Settings\BusinessController::FEATURES[$feature][0] ?? $feature)]) }}</p>
                        @else
                            <div class="d-flex gap-2">
                                <a href="{{ route('imports.template', $key) }}" class="btn btn-sm btn-default"><i class="fas fa-file-excel"></i> {{ __('Template') }}</a>
                                <a href="{{ route('imports.show', $key) }}" class="btn btn-sm btn-primary"><i class="fas fa-upload"></i> {{ __('Import') }}</a>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        @endforeach
    </div>
@endforeach
@endsection
