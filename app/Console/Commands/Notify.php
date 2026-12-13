<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Services\Alerts;
use App\Support\Tenant;
use Illuminate\Console\Command;

class Notify extends Command
{
    protected $signature = 'billtrix:notify {--business= : Only this business id}';

    protected $description = 'Send the daily alerts: due cheques, short bank balance, low stock and expiring batches';

    public function handle(Alerts $alerts): int
    {
        Business::where('is_active', true)->when($this->option('business'), fn ($q, $id) => $q->whereKey($id))
            ->each(function (Business $business) use ($alerts) {
                $sent = Tenant::run($business, fn () => $alerts->daily());
                $this->line("#{$business->id} {$business->name}: {$sent} alert(s)");
            });

        return self::SUCCESS;
    }
}
