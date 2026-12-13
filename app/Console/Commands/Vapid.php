<?php

namespace App\Console\Commands;

use App\Services\WebPush;
use Illuminate\Console\Command;

class Vapid extends Command
{
    protected $signature = 'billtrix:vapid';

    protected $description = 'Make the key pair for phone notifications (Web Push) and print the .env lines';

    public function handle(): int
    {
        [$public, $private] = WebPush::generateKeys();
        $this->info('Add these lines to .env, then run: php artisan optimize:clear');
        $this->line("BILLTRIX_VAPID_PUBLIC_KEY={$public}");
        $this->line("BILLTRIX_VAPID_PRIVATE_KEY={$private}");
        $this->line('BILLTRIX_VAPID_SUBJECT=mailto:you@example.com');
        $this->warn('Keep the private key secret. Changing the keys later means every phone has to allow notifications again.');

        return self::SUCCESS;
    }
}
