@extends('layouts.app')
@section('title', __('New Production'))
@section('content')
<form method="POST" action="{{ route('production.store') }}" id="production-form">
    @csrf
    <div class="row">
        <div class="col-lg-5">
            <x-card title="What was made">
                <div class="row">
                    <div class="col-12 mb-3">
                        <label class="form-label" for="recipe_id">{{ __('Recipe') }}</label>
                        <select name="recipe_id" id="recipe_id" class="form-select">
                            <option value="">{{ __('No recipe — enter materials by hand') }}</option>
                            @foreach ($recipes as $r)<option value="{{ $r->id }}" @selected(old('recipe_id', $recipe?->id) == $r->id)>{{ $r->name }} ({{ __('can make') }} {{ qty($canMake[$r->id] * (float) $r->output_quantity) }})</option>@endforeach
                        </select>
                    </div>
                    <div class="col-12 mb-3">
                        <label class="form-label" for="finished">{{ __('Finished item') }} <span class="text-danger">*</span></label>
                        <select id="finished" class="form-select @error('product_id') is-invalid @enderror" data-placeholder="{{ __('Search the finished item…') }}"></select>
                        <input type="hidden" name="product_id" value="{{ old('product_id') }}"><input type="hidden" name="variant_id" value="{{ old('variant_id') }}">
                        @error('product_id')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    </div>
                    <x-input name="quantity" label="Quantity made" type="number" step="any" min="0" :value="old('quantity', $recipe ? (float) $recipe->output_quantity : '')" required col="col-md-6" />
                    <x-input name="date" label="Date" type="date" :value="old('date', today()->toDateString())" :max="today()->toDateString()" required col="col-md-6" />
                    <x-select name="warehouse_id" label="Materials from" :options="$warehouses" :value="$warehouse" col="col-md-6" />
                    @feature('multi_warehouse')<x-select name="output_warehouse_id" label="Finished goods to" :options="$warehouses" :value="$warehouse" col="col-md-6" />@endfeature
                    @feature('batches')
                        <x-input name="batch_no" label="Batch no. made" col="col-md-6" help="For items that track batches." />
                        <x-input name="expiry_date" label="Expiry" type="date" col="col-md-6" />
                    @endfeature
                    <x-input name="labour_cost" label="Labour / overhead (Rs)" type="number" step="any" min="0" :value="old('labour_cost', 0)" col="col-md-6" />
                    <div class="col-md-6 mb-3">
                        <label class="form-label" for="labour_account_id">{{ __('Labour charged to') }}</label>
                        <select name="labour_account_id" id="labour_account_id" class="form-select">
                            @foreach ($accounts as $a)<option value="{{ $a->id }}" @selected(old('labour_account_id') ? old('labour_account_id') == $a->id : $a->system_key === 'production_absorbed')>{{ $a->code }} — {{ $a->name }}</option>@endforeach
                        </select>
                    </div>
                    <x-input name="notes" label="Notes" col="col-12" />
                </div>
                <p class="small text-muted mb-0">{{ __('Materials leave stock at their average cost. The finished item comes in at (materials + labour) ÷ quantity made.') }}</p>
            </x-card>
        </div>
        <div class="col-lg-7">
            <x-card title="Raw materials used" :body="false">
                @include('production._materials', ['lines' => []])
            </x-card>
            <div class="text-end"><a href="{{ route('production.index') }}" class="btn btn-default">{{ __('Cancel') }}</a> <button class="btn btn-primary"><i class="fas fa-industry"></i> {{ __('Save production') }}</button></div>
        </div>
    </div>
</form>
@endsection
@push('scripts')
<script>
$(function () {
    const recipes = @json($recipeData);
    const old = @json($oldLines);
    BT.productSelect('#finished');
    $('#finished').on('select2:select', (e) => { const p = e.params.data; $('[name=product_id]').val(p.product_id || p.id); $('[name=variant_id]').val(p.variant_id || ''); });
    function fromRecipe() {
        const r = recipes[$('#recipe_id').val()];
        if (!r) return;
        $('#finished').empty().append(new Option(r.name, r.product_id, true, true)).trigger('change');
        $('[name=product_id]').val(r.product_id); $('[name=variant_id]').val(r.variant_id || '');
        const qty = BT.num($('[name=quantity]').val()) || r.output, k = qty / (r.output || 1);
        if (!$('[name=quantity]').val()) $('[name=quantity]').val(r.output);
        Materials.clear();
        r.items.forEach((i) => Materials.add({ ...i, quantity: BT.round(i.quantity * k, 4) }));
        $('[name=labour_cost]').val(BT.round(r.labour * k, 2));
    }
    $('#recipe_id').on('change', fromRecipe);
    $('[name=quantity]').on('change', () => { if ($('#recipe_id').val()) fromRecipe(); });
    if (old.length) old.forEach((i) => Materials.add(i)); else fromRecipe();
});
</script>
@endpush
