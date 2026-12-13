{{-- "Viewing: all branches / one branch" for owners and managers on reports, lists and the dashboard.
     Adds ?view_branch=<id>, which BranchScope applies to every branch-aware query on the page. --}}
@php
    $branchOptions = auth()->user()->restrict_to_branch ? collect() : \App\Models\Branch::withoutGlobalScope('branch')->where('is_active', true)->orderBy('name')->pluck('name', 'id');
@endphp
@if ($branchOptions->count() > 1)
    <form method="GET" class="d-flex align-items-center gap-1 no-print" role="search" aria-label="{{ __('Branch') }}">
        @foreach (request()->except(['view_branch', 'page']) as $k => $v)
            @if (is_scalar($v))<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endif
        @endforeach
        <label for="view-branch" class="small text-muted text-nowrap"><i class="fas fa-store"></i></label>
        <select id="view-branch" name="view_branch" class="form-select form-select-sm" style="min-width: 150px" onchange="this.form.submit()">
            <option value="">{{ __('All branches') }}</option>
            @foreach ($branchOptions as $id => $name)<option value="{{ $id }}" @selected((int) request('view_branch') === $id)>{{ $name }}</option>@endforeach
        </select>
    </form>
    @once
    @push('scripts')
    <script>
        // Keep the chosen branch when a report's own filter form is submitted.
        document.addEventListener('submit', function (e) {
            const f = e.target, v = new URLSearchParams(location.search).get('view_branch');
            if (v && (f.getAttribute('method') || 'get').toLowerCase() === 'get' && !f.querySelector('[name=view_branch]')) {
                const i = document.createElement('input'); i.type = 'hidden'; i.name = 'view_branch'; i.value = v; f.appendChild(i);
            }
        }, true);
    </script>
    @endpush
    @endonce
@endif
