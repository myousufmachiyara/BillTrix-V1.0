<?php

namespace App\Http\Controllers;

use App\Services\ReportService;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(ReportService $reports): View
    {
        $user = auth()->user();

        return view('dashboard', [
            'stats' => $user->can('dashboard.view') ? $reports->dashboard() : null,
            // Owner / manager with several branches: one line per branch (left out when the page is filtered to a branch).
            'branches' => $user->can('dashboard.view') && ! $user->restrict_to_branch && ! request('view_branch')
                && \App\Models\Branch::where('is_active', true)->count() > 1 ? $reports->branchSummary() : null,
            'cheques' => \App\Support\Tenant::business()->feature('pdc') && $user->can('cheques.view') ? $reports->chequeWidgets() : null,
        ]);
    }
}
