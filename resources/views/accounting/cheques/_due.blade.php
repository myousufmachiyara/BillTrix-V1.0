@if ($cheque->isOpen())
    @php($d = $cheque->dueInDays())
    <span @class(['small text-nowrap', 'text-danger fw-semibold' => $d < 0, 'text-warning fw-semibold' => $d >= 0 && $d <= 3, 'text-muted' => $d > 3])>
        {{ $d < 0 ? __(':n days overdue', ['n' => -$d]) : ($d === 0 ? __('Due today') : __('in :n days', ['n' => $d])) }}
    </span>
@endif
