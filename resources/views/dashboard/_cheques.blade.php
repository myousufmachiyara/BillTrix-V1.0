{{-- Post-dated cheques: due this week, and what the bank needs for issued cheques. --}}
<div class="row">
    <div class="col-lg-7">
        <x-card :body="false">
            <x-slot:title><i class="fas fa-money-check me-1"></i> {{ __('Cheques due this week') }}</x-slot:title>
            <x-slot:actions><a href="{{ route('reports.pdc-register', ['status' => 'open', 'to' => $cheques['week_end']]) }}" class="btn btn-xs btn-default">{{ __('PDC register') }}</a></x-slot:actions>
            <div class="row g-0">
                @foreach (['received' => 'Received', 'issued' => 'Issued'] as $dir => $label)
                    <div class="col-md-6 {{ $dir === 'received' ? 'border-end' : '' }}">
                        <div class="px-3 pt-2 d-flex justify-content-between"><strong>{{ __($label) }}</strong><span class="fw-semibold" data-total="{{ $dir }}">{{ money($cheques[$dir]->sum('amount')) }}</span></div>
                        <ul class="list-group list-group-flush small">
                            @forelse ($cheques[$dir]->take(6) as $c)
                                <li class="list-group-item d-flex justify-content-between gap-2">
                                    <span><a href="{{ route('cheques.show', $c) }}">{{ $c->party->name }}</a><br>@include('accounting.cheques._due', ['cheque' => $c])</span>
                                    <span class="num text-nowrap">{{ money($c->amount) }}</span>
                                </li>
                            @empty
                                <li class="list-group-item text-muted">{{ __('Nothing due.') }}</li>
                            @endforelse
                            @if ($cheques[$dir]->count() > 6)
                                <li class="list-group-item"><a href="{{ route('cheques.index', ['direction' => $dir, 'status' => 'open', 'to' => $cheques['week_end']]) }}">{{ __('+ :n more', ['n' => $cheques[$dir]->count() - 6]) }}</a></li>
                            @endif
                        </ul>
                    </div>
                @endforeach
            </div>
        </x-card>
    </div>
    <div class="col-lg-5">
        <x-card :body="false">
            <x-slot:title><i class="fas fa-university me-1"></i> {{ __('Balance needed for issued cheques') }}</x-slot:title>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead class="table-light"><tr><th>{{ __('Bank account') }}</th><th class="num">{{ __('Balance') }}</th><th class="num">{{ __('Due 7 days') }}</th><th class="num">{{ __('Due 30 days') }}</th></tr></thead>
                    <tbody>
                    @forelse ($cheques['needs'] as $n)
                        <tr>
                            <td>{{ $n->name }}</td>
                            <td class="num">{{ $n->balance === null ? '—' : money($n->balance) }}</td>
                            <td @class(['num', 'text-danger fw-bold' => $n->short7]) @if ($n->short7) title="{{ __('Short by :a', ['a' => money($n->due7 - $n->balance)]) }}" @endif>{{ money($n->due7) }}@if ($n->short7) <i class="fas fa-exclamation-triangle"></i>@endif</td>
                            <td @class(['num', 'text-danger fw-bold' => $n->short30])>{{ money($n->due30) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="text-muted py-3">{{ __('No issued cheques due in the next 30 days.') }}</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </x-card>
    </div>
</div>
