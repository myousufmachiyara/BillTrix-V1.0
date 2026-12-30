@extends('layouts.app')
@section('title', __('Import').': '.__($importer->title()))
@section('content')
@php $r = $check['result'] ?? null; @endphp
<div class="mb-2"><a href="{{ route('imports.index') }}" class="small"><i class="fas fa-arrow-left"></i> {{ __('Import Center') }}</a></div>
<div class="row">
    <div class="col-lg-5">
        <x-card title="Upload">
            <p class="small text-muted">{{ __($importer->description()) }}</p>
            <ol class="small ps-3">
                <li><a href="{{ route('imports.template', $importer->key()) }}"><i class="fas fa-file-excel"></i> {{ __('Download the template') }}</a> — {{ __('fill the Data sheet; columns marked * are required.') }}</li>
                <li>{{ __('Upload it here. BillTrix checks every row and shows what will happen.') }}</li>
                <li>{{ __('If all is well, press Import. If not, fix the rows shown and upload again.') }}</li>
            </ol>
            <form method="POST" action="{{ route('imports.check', $importer->key()) }}" enctype="multipart/form-data" class="row g-2">
                @csrf
                <div class="col-12">
                    <label class="form-label" for="file">{{ __('Excel or CSV file') }}</label>
                    <input type="file" id="file" name="file" accept=".xlsx,.xls,.csv" @class(['form-control', 'is-invalid' => $errors->has('file')]) required>
                    @error('file')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
                @if ($importer->needsDate())
                    <x-input name="date" label="Opening date" type="date" :value="old('date', $check['options']['date'] ?? $defaultDate)" :max="today()->toDateString()" col="col-sm-6" required
                        help="Opening balances and opening stock are posted on this day (your go-live date)." />
                @endif
                <div class="col-12"><button class="btn btn-primary"><i class="fas fa-search"></i> {{ __('Check file') }}</button></div>
            </form>
            @if ($closed)
                <p class="small text-muted mt-2 mb-0"><i class="fas fa-lock"></i> {{ __('Books are closed up to :date; entries must be dated after it.', ['date' => $closed->format('d-m-Y')]) }}</p>
            @endif
        </x-card>
        <x-card title="Columns" :body="false">
            <div class="table-responsive"><table class="table table-sm small mb-0">
                @foreach ($importer->columns() as $c)
                    <tr><td class="text-nowrap">{{ $c[0] }}@if ($c[1])<span class="text-danger">*</span>@endif</td><td class="text-muted">{{ __($c[2] ?? '') }}</td></tr>
                @endforeach
            </table></div>
            @if ($importer->notes())
                <ul class="small text-muted p-3 ps-4 mb-0">@foreach ($importer->notes() as $n)<li>{{ __($n) }}</li>@endforeach</ul>
            @endif
        </x-card>
    </div>
    <div class="col-lg-7">
        @if ($r)
            @if ($r['ok'])
                <x-card title="Ready to import">
                    <p class="mb-2"><i class="fas fa-file-excel text-success"></i> <strong>{{ $check['name'] }}</strong> — {{ trans_choice(':count row checked|:count rows checked', $r['rows']) }}, {{ __('no problems found.') }}</p>
                    <div class="d-flex gap-3 mb-3">
                        <div class="border rounded px-3 py-2 text-center"><div class="h4 mb-0 text-success">{{ number_format($r['created']) }}</div><div class="small text-muted">{{ __('new') }}</div></div>
                        <div class="border rounded px-3 py-2 text-center"><div class="h4 mb-0 text-primary">{{ number_format($r['updated']) }}</div><div class="small text-muted">{{ __('updated') }}</div></div>
                    </div>
                    @if ($r['notes'])
                        <ul class="small">@foreach ($r['notes'] as $n)<li>{{ $n }}</li>@endforeach</ul>
                    @endif
                    @if (! empty($check['options']['date']))
                        <p class="small">{{ __('Opening date') }}: <strong>{{ \Carbon\Carbon::parse($check['options']['date'])->format('d-m-Y') }}</strong></p>
                    @endif
                    <div class="d-flex gap-2">
                        <form method="POST" action="{{ route('imports.run', $importer->key()) }}">@csrf<input type="hidden" name="token" value="{{ $check['token'] }}">
                            <button class="btn btn-success"><i class="fas fa-file-import"></i> {{ __('Import now') }}</button></form>
                        <form method="POST" action="{{ route('imports.discard', $importer->key()) }}">@csrf @method('DELETE')<button class="btn btn-default">{{ __('Cancel') }}</button></form>
                    </div>
                </x-card>
            @else
                <x-card :body="false">
                    <x-slot:title><span class="text-danger"><i class="fas fa-exclamation-triangle"></i> {{ trans_choice(':count row needs fixing|:count rows need fixing', count($r['errors'])) }}</span></x-slot:title>
                    <p class="small px-3 pt-3 mb-2">{{ __('Nothing was imported. Fix these rows in :file and upload it again.', ['file' => $check['name'] ?? __('the file')]) }}</p>
                    <div class="table-responsive" style="max-height: 70vh">
                        <table class="table table-sm mb-0">
                            <thead><tr><th>{{ __('Row') }}</th><th>{{ __('Problem') }}</th></tr></thead>
                            @foreach ($r['errors'] as $row => $messages)
                                <tr><td class="text-nowrap fw-semibold">{{ $row ?: __('File') }}</td><td>{!! collect($messages)->map(fn ($m) => e($m))->join('<br>') !!}</td></tr>
                            @endforeach
                        </table>
                    </div>
                </x-card>
            @endif
        @else
            <x-card title="Example">
                <div class="table-responsive"><table class="table table-sm table-bordered small mb-0">
                    <thead><tr>@foreach ($importer->headings() as $h)<th class="text-nowrap">{{ $h }}</th>@endforeach</tr></thead>
                    @foreach ($importer->examples() as $row)<tr>@foreach ($row as $v)<td class="text-nowrap">{{ $v }}</td>@endforeach</tr>@endforeach
                </table></div>
            </x-card>
        @endif
    </div>
</div>
@endsection
