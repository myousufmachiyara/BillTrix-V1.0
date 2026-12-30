<?php

namespace App\Console\Commands;

use App\Models\Business;
use Illuminate\Console\Command;

/** php artisan billtrix:plan            → list businesses and their plans
 *  php artisan billtrix:plan 3 basic    → put business #3 on the Basic plan
 *  php artisan billtrix:plan 3 default  → back to the install's default (BILLTRIX_DEFAULT_PLAN) */
class SetPlan extends Command
{
    protected $signature = 'billtrix:plan {business? : Business id} {plan? : basic, standard or default}';

    protected $description = 'Show or change the plan of a business';

    public function handle(): int
    {
        $plans = array_keys(config('billtrix.plans'));
        if (! $this->argument('business')) {
            $this->table(['#', 'Business', 'Plan'], Business::orderBy('id')->get()->map(fn ($b) => [$b->id, $b->name, $b->plan().($b->plan ? '' : ' (default)')]));

            return self::SUCCESS;
        }
        $business = Business::find($this->argument('business'));
        if (! $business) {
            $this->error('No business #'.$this->argument('business').'.');

            return self::FAILURE;
        }
        $plan = $this->argument('plan');
        if (! in_array($plan, [...$plans, 'default'], true)) {
            $this->error('Plan must be one of: '.implode(', ', $plans).', default.');

            return self::FAILURE;
        }
        $business->update(['plan' => $plan === 'default' ? null : $plan]);
        $this->info("{$business->name} is now on the {$business->fresh()->planLabel()} plan.");

        return self::SUCCESS;
    }
}
