{{-- Raw material lines (recipe and production forms). $lines: [product_id, variant_id, name, unit, quantity] --}}
<div class="card-body pb-0">
    <select id="material-search" data-placeholder="{{ __('Add a raw material…') }}" class="form-select"></select>
</div>
<div class="table-responsive">
    <table class="table table-sm align-middle mb-0" id="materials">
        <thead><tr><th>{{ __('Material') }}</th><th style="width:150px" class="num">{{ __('Quantity') }}</th><th style="width:70px">{{ __('Unit') }}</th><th class="num d-none d-sm-table-cell" style="width:110px">{{ __('In stock') }}</th><th style="width:30px"></th></tr></thead>
        <tbody></tbody>
    </table>
</div>
@error('items')<div class="text-danger small px-3 py-2">{{ $message }}</div>@enderror
@foreach ($errors->get('items.*') as $m)<div class="text-danger small px-3 pb-2">{{ $m[0] }}</div>@endforeach
@push('scripts')
<script>
window.Materials = (function () {
    const $body = $('#materials tbody');
    let n = 0;
    function add(l) {
        const key = l.product_id + '-' + (l.variant_id || '');
        const $hit = $body.find(`tr[data-key="${key}"]`);
        if ($hit.length) { const $q = $hit.find('[data-qty]'); $q.val(BT.round(BT.num($q.val()) + (l.quantity || 1), 4)); return; }
        const i = n++;
        $body.append(`<tr data-key="${key}">
            <td><input type="hidden" name="items[${i}][product_id]" value="${l.product_id}">${l.variant_id ? `<input type="hidden" name="items[${i}][variant_id]" value="${l.variant_id}">` : ''}${BT.esc(l.name)}</td>
            <td><input type="number" step="any" min="0" name="items[${i}][quantity]" value="${l.quantity ?? 1}" class="form-control form-control-sm text-end" data-qty required></td>
            <td class="small text-muted">${BT.esc(l.unit || '')}</td>
            <td class="num small d-none d-sm-table-cell" data-stock>${l.stock === null || l.stock === undefined ? '' : BT.qty(l.stock)}</td>
            <td><button type="button" class="btn btn-link text-danger p-0" data-remove><i class="fas fa-times"></i></button></td></tr>`);
    }
    $body.on('click', '[data-remove]', function () { $(this).closest('tr').remove(); });
    BT.productSelect('#material-search', () => ({ warehouse_id: $('[name=warehouse_id]').val() || '' }));
    $('#material-search').on('select2:select', (e) => {
        const p = e.params.data;
        add({ product_id: p.product_id || p.id, variant_id: p.variant_id || null, name: p.text, unit: (p.units || [])[0]?.name || '', quantity: 1, stock: p.stock });
        $('#material-search').val(null).trigger('change');
    });
    return { add, clear: () => $body.empty(), count: () => $body.find('tr').length };
})();
@foreach ($lines as $l) Materials.add(@json($l)); @endforeach
</script>
@endpush
