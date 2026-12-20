<?php

namespace Modules\Vehicles\Console;

use Illuminate\Console\Command;
use Modules\Vehicles\FuelCardAlerts;

class TickFuelCards extends Command
{
    protected $signature = 'vehicles:fuel-cards-tick';

    protected $description = 'Send fuel-card renewal reminders and retry failed allowance alerts.';

    public function handle(): int
    {
        $sent = FuelCardAlerts::tick();
        $this->info("fuel-card alerts processed ({$sent})");

        return self::SUCCESS;
    }
}
