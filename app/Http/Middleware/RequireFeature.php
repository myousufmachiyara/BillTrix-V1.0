<?php

namespace App\Http\Middleware;

use App\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Blocks routes for features the business has switched off. Usage: ->middleware('feature:pos') */
class RequireFeature
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        $business = Tenant::business();
        if (! $business->planAllows($feature)) {
            abort(403, __('This is part of the :plan plan. Contact BillTrix to upgrade.', ['plan' => $business->planLabel($business::planFor($feature))]));
        }
        abort_unless($business->feature($feature), 404);

        return $next($request);
    }
}
