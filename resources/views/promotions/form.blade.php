@extends('layouts.app')
@section('title', $offer->exists ? __('Edit offer') : __('New offer'))
@section('content')
<form method="POST" action="{{ $offer->exists ? route('promotions.update', $offer) : route('promotions.store') }}" id="offer-form">
    @csrf @if ($offer->exists) @method('PUT') @endif
    <div class="row"><div class="col-lg-8">
    <x-card>
        <div class="row">
            <x-input name="name" label="Name" :value="$offer->name" required col="col-md-8" placeholder="{{ __('e.g. Eid Sale 20%') }}" />
            <div class="col-md-4 mb-3"><label class="form-label">&nbsp;</label>
                <div class="form-check form-switch mt-2"><input type="hidden" name="is_active" value="0"><input class="form-check-input" type="checkbox" role="switch" name="is_active" value="1" id="is_active" @checked(old('is_active', $offer->is_active))><label class="form-check-label" for="is_active">{{ __('On') }}</label></div></div>
            <x-select name="type" label="Kind of offer" :options="\App\Models\Promotion::TYPES" :value="$offer->type" col="col-md-6" />
            <div class="col-md-6 mb-3" data-for="percent bill">
                <label class="form-label" for="value">{{ __('% off') }}</label>
                <div class="input-group"><input type="number" step="any" min="0" max="100" name="value" id="value" value="{{ old('value', $offer->value ? (float) $offer->value : '') }}" @class(['form-control', 'is-invalid' => $errors->has('value')])><span class="input-group-text">%</span></div>
                @error('value')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-6 mb-3" data-for="buy_get">
                <label class="form-label">{{ __('Buy') }} / {{ __('get free') }}</label>
                <div class="input-group"><input type="number" step="any" min="0" name="buy_qty" value="{{ old('buy_qty', $offer->buy_qty ? (float) $offer->buy_qty : '') }}" class="form-control" placeholder="2"><span class="input-group-text">+</span>
                    <input type="number" step="any" min="0" name="get_qty" value="{{ old('get_qty', $offer->get_qty ? (float) $offer->get_qty : '') }}" class="form-control" placeholder="1"><span class="input-group-text">{{ __('free') }}</span></div>
                @error('buy_qty')<div class="text-danger small">{{ $message }}</div>@enderror
            </div>
            <div class="col-md-6" data-for="bill">
                <x-input name="min_amount" label="When the bill is at least (Rs)" type="number" step="any" min="0" :value="$offer->min_amount ? (float) $offer->min_amount : ''" col="col-12" />
            </div>
            <div class="col-12" data-for="percent buy_get">
                <div class="row">
                    <x-select name="applies_to" label="On" :options="\App\Models\Promotion::TARGETS" :value="$offer->applies_to" col="col-md-6" />
                    <div class="col-md-6 mb-3" data-target="category">
                        <label class="form-label" for="category_id">{{ __('Category') }}</label>
                        <select name="category_id" id="category_id" @class(['form-select', 'is-invalid' => $errors->has('category_id')])>
                            <option value="">—</option>
                            @foreach ($categories->whereNull('parent_id') as $c)
                                <option value="{{ $c->id }}" @selected(old('category_id', $offer->category_id) == $c->id)>{{ $c->name }}</option>
                                @foreach ($categories->where('parent_id', $c->id) as $sub)<option value="{{ $sub->id }}" @selected(old('category_id', $offer->category_id) == $sub->id)>&nbsp;&nbsp;› {{ $sub->name }}</option>@endforeach
                            @endforeach
                        </select>
                        <div class="form-text">{{ __('Includes its subcategories.') }}</div>
                        @error('category_id')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    </div>
                    <div class="col-12 mb-3" data-target="products">
                        <label class="form-label" for="product_ids">{{ __('Items') }}</label>
                        <select name="product_ids[]" id="product_ids" multiple class="form-select" data-placeholder="{{ __('Search items…') }}">
                            @foreach ($chosen as $p)<option value="{{ $p->id }}" selected>{{ $p->name }}@if ($p->sku) [{{ $p->sku }}]@endif</option>@endforeach
                        </select>
                        @error('product_ids')<div class="text-danger small">{{ $message }}</div>@enderror
                    </div>
                </div>
            </div>
            <x-input name="starts_on" label="From" type="date" :value="$offer->starts_on?->toDateString()" col="col-md-6" />
            <x-input name="ends_on" label="Until (blank = no end)" type="date" :value="$offer->ends_on?->toDateString()" col="col-md-6" />
        </div>
        <div class="text-end"><a href="{{ route('promotions.index') }}" class="btn btn-default">{{ __('Cancel') }}</a> <button class="btn btn-primary"><i class="fas fa-save"></i> {{ __('Save') }}</button></div>
    </x-card>
    </div>
    <div class="col-lg-4"><x-card title="How offers work">
        <ul class="small mb-0 ps-3">
            <li>{{ __('% off items: e.g. 20% off everything in Garments.') }}</li>
            <li>{{ __('Buy X get Y free: e.g. buy 2 get 1 — on 3 pieces, 1 is free (shown as a line discount).') }}</li>
            <li>{{ __('% off the bill: e.g. 5% off bills of Rs 10,000 or more.') }}</li>
            <li>{{ __('A line gets its best offer; if the cashier gives a bigger discount, that is used instead.') }}</li>
            <li>{{ __('Offers count as discounts in the accounts and in the sales reports.') }}</li>
        </ul>
    </x-card></div>
    </div>
</form>
@endsection
@push('scripts')
<script>
$(function () {
    const sync = () => {
        const type = $('#type').val(), target = $('#applies_to').val();
        $('[data-for]').each(function () { $(this).toggle($(this).data('for').split(' ').includes(type)); });
        $('[data-target]').each(function () { $(this).toggle($(this).data('target') === target); });
    };
    $('#type, #applies_to').on('change', sync);
    sync();
    // One entry per product (an offer on a product covers all its variations).
    $('#product_ids').select2({
        theme: 'bootstrap', placeholder: $('#product_ids').data('placeholder'), width: '100%',
        ajax: { url: BT.urls.products, delay: 200, data: (p) => ({ q: p.term }),
            processResults: (d) => { const seen = {}; return { results: (d.results || []).filter((r) => { const id = r.product_id || r.id; if (seen[id]) return false; seen[id] = 1; return true; })
                .map((r) => ({ id: r.product_id || r.id, text: r.variant_id ? r.text.split(' — ')[0] : r.text })) }; } },
    });
});
</script>
@endpush
