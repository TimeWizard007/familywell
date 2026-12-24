<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Public demo family: wiped and re-seeded at the top of every hour. It was nightly at first, but
// visitors vandalize the demo within hours, so hourly keeps it presentable. Runs on the prod
// `scheduler` worker (schedule:work); withoutOverlapping so a slow reset never races the next tick.
// Module-owned schedules live in their service providers; this one is core, so it lives here.
// See App\Console\Commands\DemoReset.
Schedule::command('demo:reset')->hourly()->withoutOverlapping();

// Reversible delete: remove items that sat in the trash past config('familywell.trash_days'). Daily, off-peak.
// See App\Console\Commands\PurgeTrash and App\Support\Trash\Trash.
Schedule::command('trash:purge')->dailyAt('03:30')->withoutOverlapping();

// Image HEALTHCHECK for the scheduler role. A live `schedule:work` process is not enough: this
// heartbeat proves the scheduler is still performing work. The file lives in the container temp
// directory so the probe does not write family storage or query the database.
Schedule::call(function () {
    file_put_contents(sys_get_temp_dir().'/familywell-scheduler-heartbeat', (string) time());
})->everyMinute()->name('familywell-scheduler-heartbeat');
