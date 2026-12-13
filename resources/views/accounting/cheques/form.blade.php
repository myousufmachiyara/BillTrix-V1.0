@php
    $editing = $cheque->exists;
    $direction = old('direction', $cheque->direction);
    $party = old('party_id') ? \App\Models\Party::find(old('party_id')) : ($cheque->party_id ? \App\Models\Party::find($cheque->party_id) : null);
@endphp
@extends('layouts.app')
@section('title', $editing ? __('Edit cheque').' '.$cheque->cheque_no : __('New cheque'))
@section('content')
<form method="POST" action="{{ $editing ? route('cheques.update', $cheque) : route('cheques.store') }}" enctype="multipart/form-data" autocomplete="off" id="cheque-form">
    @csrf @if ($editing) @method('PUT') @endif
    <div class="row">
        <div class="col-lg-8">
            <x-card>
                <div class="mb-3">
                    <div class="btn-group" role="group" aria-label="{{ __('Direction') }}">
                        <input type="radio" class="btn-check" name="direction" id="dir-received" value="received" @checked($direction === 'received') @disabled($editing)>
                        <label class="btn btn-outline-primary" for="dir-received"><i class="fas fa-arrow-down"></i> {{ __('Received from customer') }}</label>
                        <input type="radio" class="btn-check" name="direction" id="dir-issued" value="issued" @checked($direction === 'issued') @disabled($editing)>
                        <label class="btn btn-outline-primary" for="dir-issued"><i class="fas fa-arrow-up"></i> {{ __('Issued to supplier') }}</label>
                    </div>
                    @if ($editing)<input type="hidden" name="direction" value="{{ $direction }}">@endif
                </div>
                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label class="form-label" id="party-label">{{ $direction === 'received' ? __('Customer') : __('Supplier') }} <span class="text-danger">*</span></label>
                        <x-party-select :party="$party" :type="$direction === 'received' ? 'customer' : 'supplier'" required />
                    </div>
                    <x-input name="amount" label="Amount" type="number" step="0.01" min="0.01" :value="$cheque->amount ? (float) $cheque->amount : null" required col="col-md-3" class="form-control text-end" />
                    <x-input name="cheque_date" label="Cheque date" type="date" :value="$cheque->cheque_date?->toDateString()" required col="col-md-3" help="The date it can be presented." />
                    <x-input name="cheque_no" label="Cheque no." :value="$cheque->cheque_no" required col="col-md-4" />
                    <div class="col-md-4 mb-3">
                        <label class="form-label" for="bank_name"><span data-dir="received">{{ __('Drawer\'s bank') }}</span><span data-dir="issued">{{ __('Our bank') }}</span> <span class="text-danger">*</span></label>
                        <input name="bank_name" id="bank_name" class="form-control" list="bank-names" value="{{ old('bank_name', $cheque->bank_name) }}" required maxlength="100" placeholder="{{ __('e.g. Meezan Bank') }}">
                        <datalist id="bank-names">@foreach ($bankNames->merge(\App\Support\Pakistan::BANKS)->unique() as $b)<option value="{{ $b }}">@endforeach</datalist>
                    </div>
                    <div class="col-md-4 mb-3">
                        <label class="form-label" for="bank_account_id"><span data-dir="received">{{ __('Deposit into') }}</span><span data-dir="issued">{{ __('Drawn from') }}</span></label>
                        <select name="bank_account_id" id="bank_account_id" class="form-select">
                            <option value="">{{ __('Decide later') }}</option>
                            @foreach ($banks as $id => $name)<option value="{{ $id }}" @selected((int) old('bank_account_id', $cheque->bank_account_id) === $id)>{{ $name }}</option>@endforeach
                        </select>
                    </div>
                    @if ($branches->count() > 1)
                        <x-select name="branch_id" label="Branch" :options="$branches" :value="$cheque->branch_id ?? auth()->user()->branch_id" col="col-md-4" />
                    @endif
                    <div class="col-md-8 mb-3">
                        <label class="form-label" for="image">{{ __('Photo of the cheque (optional)') }}</label>
                        <input type="file" name="image" id="image" accept="image/*" capture="environment" class="form-control">
                        @if ($cheque->image_path)<div class="small mt-1"><a href="{{ asset('storage/'.$cheque->image_path) }}" target="_blank" rel="noopener">{{ __('Current photo') }}</a></div>@endif
                    </div>
                    <x-input name="remarks" label="Remarks" :value="$cheque->remarks" col="col-12" />
                </div>
                <p class="small text-muted mb-3"><i class="fas fa-info-circle"></i> {{ __('Nothing is posted to the accounts until the cheque clears. Then a receipt or payment is posted automatically.') }}</p>
                <div class="text-end">
                    <a href="{{ route('cheques.index', ['direction' => $direction]) }}" class="btn btn-default">{{ __('Cancel') }}</a>
                    @unless ($editing)<button type="submit" name="save_new" value="1" class="btn btn-outline-primary">{{ __('Save & New') }}</button>@endunless
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save"></i> {{ __('Save') }}</button>
                </div>
            </x-card>
        </div>
        <div class="col-lg-4">
            <x-card title="Invoices this cheque settles">
                <div id="alloc-empty" class="text-muted small">{{ __('Optional. Choose a party to see their open invoices.') }}</div>
                <div id="alloc-balance" class="mb-2 small"></div>
                <table class="table table-sm d-none" id="alloc-table">
                    <thead><tr><th>{{ __('Invoice') }}</th><th class="num">{{ __('Due') }}</th><th class="num" style="width:110px">{{ __('Apply') }}</th></tr></thead>
                    <tbody></tbody>
                    <tfoot><tr><td colspan="2"><a href="#" id="alloc-auto" class="small">{{ __('Apply oldest first') }}</a></td><td class="num" id="alloc-total">0.00</td></tr></tfoot>
                </table>
            </x-card>
        </div>
    </div>
</form>
@endsection
@push('scripts')
<script>
(function ($) {
    const planned = @js(collect(old('allocations', $cheque->allocations ?? []))->filter(fn ($a) => ! empty($a['amount']))->mapWithKeys(fn ($a) => [$a['invoice_id'] => (float) $a['amount']]));
    const $party = $('[name=party_id]');
    const dir = () => $('[name=direction]:checked').val() || @js($direction);

    function showDir() {
        const d = dir();
        $('[data-dir]').each(function () { $(this).toggleClass('d-none', $(this).data('dir') !== d); });
        $('#party-label').contents().first()[0].textContent = d === 'received' ? BT.t('Customer') + ' ' : BT.t('Supplier') + ' ';
        $party.data('type', d === 'received' ? 'customer' : 'supplier');
    }
    function load(id) {
        const $tb = $('#alloc-table tbody').empty();
        $('#alloc-table').addClass('d-none'); $('#alloc-empty').removeClass('d-none'); $('#alloc-balance').text('');
        if (!id) return;
        $.getJSON(@js(route('parties.open-invoices', '__ID__')).replace('__ID__', id), { for: dir() === 'received' ? 'receipt' : 'payment' }, function (d) {
            $('#alloc-balance').html(BT.t('Balance') + ': <strong>' + BT.money(Math.abs(d.balance)) + (d.balance > 0 ? ' Dr' : d.balance < 0 ? ' Cr' : '') + '</strong>');
            if (!d.invoices.length) return;
            d.invoices.forEach((i, n) => $tb.append(`<tr><td>${BT.esc(i.number)}<div class="small text-muted">${i.date}</div></td><td class="num">${BT.money(i.balance)}</td>
                <td><input type="hidden" name="allocations[${n}][invoice_id]" value="${i.id}"><input type="number" step="0.01" min="0" max="${i.balance}" name="allocations[${n}][amount]"
                class="form-control form-control-sm text-end alloc" data-max="${i.balance}" value="${planned[i.id] || ''}"></td></tr>`));
            $('#alloc-table').removeClass('d-none'); $('#alloc-empty').addClass('d-none'); sum();
        });
    }
    function sum() {
        let t = 0; $('.alloc').each(function () { t += BT.num(this.value); });
        $('#alloc-total').text(BT.money(t)).toggleClass('text-danger', t > BT.num($('[name=amount]').val()) + 0.001);
    }
    $(document).on('input', '.alloc,[name=amount]', sum);
    $('#alloc-auto').on('click', function (e) {
        e.preventDefault();
        let left = BT.num($('[name=amount]').val());
        $('.alloc').each(function () { const v = Math.min(left, +$(this).data('max')); this.value = v > 0 ? v.toFixed(2) : ''; left = BT.round(left - Math.max(v, 0)); });
        sum();
    });
    $('[name=direction]').on('change', function () { showDir(); $party.val(null).trigger('change'); load(null); });
    $party.on('change', function () { load(this.value); });
    showDir();
    if ($party.val()) load($party.val());
})(jQuery);
</script>
@endpush
