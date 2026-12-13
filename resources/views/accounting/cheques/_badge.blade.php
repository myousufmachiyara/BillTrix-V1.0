<span class="badge bg-{{ \App\Models\Cheque::BADGES[$cheque->status] ?? 'secondary' }}">{{ __(\App\Models\Cheque::STATUSES[$cheque->status]) }}</span>
