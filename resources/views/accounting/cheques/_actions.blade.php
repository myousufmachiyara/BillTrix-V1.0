{{-- Action buttons for one cheque (needs the action modal on the page). --}}
@php($labels = ['deposit' => ['Deposit', 'fa-university', 'info'], 'clear' => ['Clear', 'fa-check', 'success'], 'bounce' => ['Bounce', 'fa-times', 'danger'],
    'cancel' => ['Cancel', 'fa-ban', 'secondary'], 'return' => ['Return', 'fa-undo', 'secondary']])
@foreach ($cheque->actions() as $a)
    @continue(in_array($a, ['clear', 'bounce'], true) ? ! auth()->user()->can('cheques.clear') : ! auth()->user()->can('cheques.edit'))
    <button type="button" class="btn btn-{{ $size ?? 'sm' }} btn-outline-{{ $labels[$a][2] }}" data-cheque-action="{{ $a }}" data-direction="{{ $cheque->direction }}"
        data-url="{{ route('cheques.action', [$cheque, $a]) }}" data-bank="{{ $cheque->bank_account_id }}"
        data-title="{{ __($labels[$a][0]) }} · {{ $cheque->cheque_no }} · {{ money($cheque->amount) }}"><i class="fas {{ $labels[$a][1] }}"></i> {{ __($labels[$a][0]) }}</button>
@endforeach
