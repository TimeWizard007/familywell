<?php

namespace Modules\Wallet\Console;

use Illuminate\Console\Command;
use Modules\Wallet\WalletReminders;

class NotifyWallet extends Command
{
    protected $signature = 'wallet:notify {--retry : Retry failed wallet reminder deliveries only}';

    protected $description = 'Remind members about wallet items that expire soon, in the family time zone.';

    public function handle(): int
    {
        $sent = WalletReminders::sweep((bool) $this->option('retry'));
        $this->info("Wallet reminders: {$sent} delivery(ies) sent.");

        return self::SUCCESS;
    }
}
