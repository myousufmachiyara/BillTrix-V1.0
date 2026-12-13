{{-- One dialog for every cheque action: the button that opens it sets the action, title and which fields show. --}}
<div class="modal fade" id="cheque-action" tabindex="-1" aria-labelledby="cheque-action-title" aria-hidden="true">
    <div class="modal-dialog">
        <form method="POST" class="modal-content" id="cheque-action-form">
            @csrf
            <div class="modal-header"><h5 class="modal-title" id="cheque-action-title"></h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button></div>
            <div class="modal-body">
                <p class="small text-muted" id="cheque-action-help"></p>
                <div class="mb-3"><label class="form-label" for="ca-date">{{ __('Date') }}</label><input type="date" name="date" id="ca-date" class="form-control" value="{{ now()->toDateString() }}" required></div>
                <div class="mb-3" data-for="deposit clear"><label class="form-label" for="ca-bank">{{ __('Bank account') }}</label>
                    <select name="bank_account_id" id="ca-bank" class="form-select">
                        <option value="">{{ __('Choose…') }}</option>
                        @foreach ($banks as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                </div>
                <div class="mb-3" data-for="bounce-received"><label class="form-label" for="ca-charge">{{ __('Bounce charge to customer (optional)') }}</label><input type="number" step="0.01" min="0" name="bounce_charge" id="ca-charge" class="form-control text-end"></div>
                <div><label class="form-label" for="ca-remarks">{{ __('Remarks') }}</label><textarea name="remarks" id="ca-remarks" rows="2" class="form-control" maxlength="500"></textarea></div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-default" data-bs-dismiss="modal">{{ __('Cancel') }}</button><button class="btn btn-primary" id="cheque-action-go">{{ __('Save') }}</button></div>
        </form>
    </div>
</div>
@push('scripts')
<script>
(function ($) {
    const help = {
        deposit: @js(__('Sent to the bank. Nothing is posted to the accounts until it clears.')),
        clear: @js(__('The money has moved. A receipt or payment is posted to the party and the bank account now.')),
        bounce: @js(__('Dishonoured. If it had cleared, the posting is reversed and the party\'s balance goes back.')),
        cancel: @js(__('Not going to be presented. Nothing is posted; the history is kept.')),
        return: @js(__('Handed back to the party. Nothing is posted; the history is kept.')),
    };
    $(document).on('click', '[data-cheque-action]', function () {
        const $b = $(this), a = $b.data('cheque-action');
        $('#cheque-action-form').attr('action', $b.data('url'));
        $('#cheque-action-title').text($b.data('title'));
        $('#cheque-action-help').text(help[a] || '');
        $('#ca-bank').val($b.data('bank') || '');
        $('#cheque-action [data-for]').each(function () {
            const f = $(this).data('for').split(' ');
            $(this).toggleClass('d-none', !(f.includes(a) || f.includes(a + '-' + $b.data('direction'))));
        });
        $('#ca-bank').prop('required', a === 'clear');
        $('#cheque-action-go').toggleClass('btn-danger', a === 'bounce').toggleClass('btn-primary', a !== 'bounce');
        bootstrap.Modal.getOrCreateInstance(document.getElementById('cheque-action')).show();
    });
})(jQuery);
</script>
@endpush
