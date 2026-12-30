@extends('layouts.app')
@section('title', __('Recipes (BOM)'))
@section('header-actions')
    @can('production.recipes')<a href="{{ route('recipes.create') }}" class="btn btn-primary btn-sm"><i class="fas fa-plus"></i> {{ __('New recipe') }}</a>@endcan
@endsection
@section('content')
<x-card :body="false">
    <div class="table-responsive">
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light"><tr><th>{{ __('Recipe') }}</th><th>{{ __('Makes') }}</th><th class="d-none d-md-table-cell">{{ __('Materials') }}</th>
                <th class="num">{{ __('Cost now / unit') }}</th><th class="num d-none d-sm-table-cell">{{ __('Can make now') }}</th><th></th></tr></thead>
            <tbody>
            @forelse ($recipes as $r)
                @php
                    $material = $r->items->sum(fn ($i) => (float) $i->quantity * (float) ($i->variant?->avg_cost ?? $i->product?->avg_cost));
                    $unit = ($material + (float) $r->labour_cost) / max((float) $r->output_quantity, 0.0001);
                @endphp
                <tr @class(['text-muted' => ! $r->is_active])>
                    <td class="fw-semibold">{{ $r->name }}@unless ($r->is_active) <span class="badge bg-secondary">{{ __('Off') }}</span>@endunless</td>
                    <td>{{ $r->label() }}<div class="small text-muted">{{ __('per batch') }}: {{ qty($r->output_quantity) }} {{ $r->product?->unit?->short_name }}</div></td>
                    <td class="d-none d-md-table-cell small">{{ $r->items->map(fn ($i) => qty($i->quantity).' × '.$i->product?->name)->join(', ') }}</td>
                    <td class="num">{{ money($unit) }}</td>
                    <td class="num d-none d-sm-table-cell">{{ qty($canMake[$r->id] * (float) $r->output_quantity) }}</td>
                    <td class="text-end text-nowrap">
                        @can('production.create')<a href="{{ route('production.create', ['recipe' => $r->id]) }}" class="btn btn-xs btn-success"><i class="fas fa-industry"></i> {{ __('Produce') }}</a>@endcan
                        @can('production.recipes')<a href="{{ route('recipes.edit', $r) }}" class="btn btn-xs btn-default"><i class="fas fa-edit"></i></a> <x-delete :action="route('recipes.destroy', $r)" confirm="Delete this recipe?" />@endcan
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-center text-muted py-5">{{ __('No recipes yet. A recipe lists the raw materials one batch of a finished item uses.') }}</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</x-card>
@endsection
