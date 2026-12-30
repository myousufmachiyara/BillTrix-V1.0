@extends('layouts.app')
@section('title', $recipe->exists ? __('Edit recipe') : __('New recipe'))
@section('content')
<form method="POST" action="{{ $recipe->exists ? route('recipes.update', $recipe) : route('recipes.store') }}">
    @csrf @if ($recipe->exists) @method('PUT') @endif
    <div class="row">
        <div class="col-lg-5">
            <x-card title="Finished item">
                <div class="row">
                    <x-input name="name" label="Recipe name" :value="$recipe->name" required col="col-12" placeholder="{{ __('e.g. Lawn Suit 3pc — standard') }}" />
                    <div class="col-12 mb-3">
                        <label class="form-label" for="finished">{{ __('Makes') }} <span class="text-danger">*</span></label>
                        <select id="finished" class="form-select @error('product_id') is-invalid @enderror" data-placeholder="{{ __('Search the finished item…') }}">
                            @if ($recipe->product)<option selected>{{ $recipe->product->name }}{{ $recipe->variant ? ' — '.$recipe->variant->name : '' }}</option>@endif
                        </select>
                        <input type="hidden" name="product_id" value="{{ old('product_id', $recipe->product_id) }}"><input type="hidden" name="variant_id" value="{{ old('variant_id', $recipe->variant_id) }}">
                        @error('product_id')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                    </div>
                    <x-input name="output_quantity" label="One batch makes (base units)" type="number" step="any" min="0" :value="$recipe->output_quantity ? (float) $recipe->output_quantity : 1" required col="col-md-6" />
                    <x-input name="labour_cost" label="Labour / overhead per batch (Rs)" type="number" step="any" min="0" :value="(float) $recipe->labour_cost" col="col-md-6" help="Stitching, packing, electricity … added to the cost." />
                    <x-input name="notes" label="Notes" type="textarea" rows="2" :value="$recipe->notes" col="col-12" />
                    @if ($recipe->exists)<x-check name="is_active" label="In use" :checked="$recipe->is_active" col="col-12" />@endif
                </div>
            </x-card>
        </div>
        <div class="col-lg-7">
            <x-card title="Raw materials for one batch" :body="false">
                @include('production._materials', ['lines' => old('items') ? [] : $lines])
            </x-card>
            <div class="text-end"><a href="{{ route('recipes.index') }}" class="btn btn-default">{{ __('Cancel') }}</a> <button class="btn btn-primary"><i class="fas fa-save"></i> {{ __('Save') }}</button></div>
        </div>
    </div>
</form>
@endsection
@push('scripts')
<script>
$(function () {
    BT.productSelect('#finished');
    $('#finished').on('select2:select', (e) => { const p = e.params.data; $('[name=product_id]').val(p.product_id || p.id); $('[name=variant_id]').val(p.variant_id || ''); });
});
</script>
@endpush
