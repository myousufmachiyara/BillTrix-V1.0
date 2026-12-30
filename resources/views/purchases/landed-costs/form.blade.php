@extends('layouts.app')
@section('title', __('Extra purchase expenses'))
@section('content')
<form method="POST" action="{{ route('landed-costs.store') }}" id="lc-form">
    @csrf
    <div class="row">
        <div class="col-xl-8">
            <x-card title="Purchase bills">
                <p class="small text-muted">{{ __('Customs, transport, clearing or loading paid after the bill. The amount is spread over the items of these bills and added to their cost.') }}</p>
                <div class="mb-3">
                    <label class="form-label" for="invoice_ids">{{ __('Bills') }} <span class="text-danger">*</span></label>
                    <select name="invoice_ids[]" id="invoice_ids" multiple @class(['form-select select2', 'is-invalid' => $errors->has('invoice_ids')]) data-placeholder="{{ __('Choose one or more purchase bills') }}" required>
                        @foreach ($bills as $b)
                            <option value="{{ $b->id }}" @selected(in_array($b->id, old('invoice_ids', $selected)))>{{ $b->number }} · {{ $b->party?->name }} · {{ $b->date->format('d-m-Y') }} · {{ money($b->total) }}@if ($b->reference) · #{{ $b->reference }}@endif</option>
                        @endforeach
                    </select>
                    @error('invoice_ids')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                </div>
            </x-card>
            <x-card title="Expenses" :body="false">
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0" id="charges">
                        <thead><tr><th>{{ __('Description') }}</th><th class="num">{{ __('Amount') }}</th><th>{{ __('Paid from') }}</th><th>{{ __('Owed to (supplier)') }}</th><th></th></tr></thead>
                        <tbody>
                        @foreach (old('charges', [['description' => __('Transport'), 'amount' => '', 'account_id' => '', 'party_id' => '']]) as $i => $c)
                            <tr>
                                <td><input name="charges[{{ $i }}][description]" value="{{ $c['description'] ?? '' }}" class="form-control form-control-sm" style="min-width:140px" maxlength="120" list="lc-descriptions"></td>
                                <td><input name="charges[{{ $i }}][amount]" value="{{ $c['amount'] ?? '' }}" type="number" step="0.01" min="0" class="form-control form-control-sm text-end" style="min-width:110px" data-amount></td>
                                <td><select name="charges[{{ $i }}][account_id]" class="form-select form-select-sm" style="min-width:190px" data-paid-from>
                                    <option value="">{{ __('On credit — owed to a supplier') }}</option>
                                    @foreach ($accounts as $a)<option value="{{ $a->id }}" @selected(($c['account_id'] ?? '') == $a->id)>{{ $a->name }}</option>@endforeach
                                </select></td>
                                <td style="min-width:200px"><x-party-select :name="'charges['.$i.'][party_id]'" type="supplier" class="form-select form-select-sm" placeholder="Supplier, e.g. transporter" :party="! empty($c['party_id']) ? \App\Models\Party::find($c['party_id']) : null" /></td>
                                <td><button type="button" class="btn btn-xs btn-default" data-remove title="{{ __('Remove') }}"><i class="fas fa-times"></i></button></td>
                            </tr>
                        @endforeach
                        </tbody>
                        <tfoot><tr><td><button type="button" class="btn btn-sm btn-default" id="add-charge"><i class="fas fa-plus"></i> {{ __('Add expense') }}</button></td>
                            <th class="num" id="lc-total">0.00</th><td colspan="3"></td></tr></tfoot>
                    </table>
                </div>
                @error('charges')<div class="text-danger small px-3 pb-2">{{ $message }}</div>@enderror
                @foreach ($errors->get('charges.*') as $messages)<div class="text-danger small px-3 pb-2">{{ $messages[0] }}</div>@endforeach
            </x-card>
            <datalist id="lc-descriptions">@foreach (['Transport', 'Freight', 'Customs duty', 'Clearing agent', 'Loading / unloading', 'Insurance', 'Packing'] as $d)<option value="{{ __($d) }}">@endforeach</datalist>
        </div>
        <div class="col-xl-4">
            <x-card title="Details">
                <div class="row">
                    <x-input name="date" label="Date" type="date" :value="old('date', today()->toDateString())" :max="today()->toDateString()" col="col-12" required />
                    <x-select name="method" label="Spread over items" :options="['value' => 'By value (cost of each line)', 'quantity' => 'By quantity (pieces)']" :value="old('method', 'value')" col="col-12" />
                    <x-input name="notes" label="Notes" type="textarea" :value="old('notes')" col="col-12" rows="2" />
                </div>
                <p class="small text-muted">{{ __('Items still in stock get a higher average cost. The share for items already sold goes to cost of goods sold.') }}</p>
                <button class="btn btn-primary w-100"><i class="fas fa-save"></i> {{ __('Save') }}</button>
            </x-card>
        </div>
    </div>
</form>
@endsection
@push('scripts')
<script>
$(function () {
    const $body = $('#charges tbody');
    const sync = () => {
        let t = 0;
        $body.find('[data-amount]').each(function () { t += parseFloat(this.value) || 0; });
        $('#lc-total').text(t.toLocaleString('en-PK', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
        $body.find('tr').each(function () {
            const credit = !$(this).find('[data-paid-from]').val();
            $(this).find('[data-party-select]').prop('disabled', !credit).closest('td').toggleClass('opacity-50', !credit);
        });
    };
    $('#add-charge').on('click', function () {
        const $row = $body.find('tr:first').clone();
        const n = Date.now();
        $row.find('input, select').each(function () {
            this.name = this.name.replace(/charges\[\w+\]/, 'charges[' + n + ']');
            if (this.tagName === 'INPUT') this.value = '';
        });
        $row.find('[data-party-select]').removeClass('select2-hidden-accessible').next('.select2').remove();
        $row.find('[data-party-select]').html('<option value=""></option>');
        $body.append($row);
        BT.partySelect($row.find('[data-party-select]'));
        sync();
    });
    $body.on('click', '[data-remove]', function () { if ($body.find('tr').length > 1) { $(this).closest('tr').remove(); sync(); } });
    $body.on('input change', 'input, select', sync);
    sync();
});
</script>
@endpush
