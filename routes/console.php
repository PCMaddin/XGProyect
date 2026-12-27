<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// withoutOverlapping() keeps its lock for 24 hours when the scheduler is
// killed while the command runs (every deployment ends it): each command
// names how long it can really take, or WAX payments would wait a day

// the universe of the month, see config/instances.php; needs the scheduler
// in the server's crontab: * * * * * php artisan schedule:run
// the whole first week, not only on the first: a server that was down then,
// or a first try that failed, is made up for. The month's universe is made
// once; switched on later in the month, it waits for the next one
Schedule::command('xgp:instance:monthly')
    ->cron('5 0 1-7 * *')
    ->when(static fn (): bool => (bool) config('instances.monthly.enabled'))
    ->withoutOverlapping(30);

// dark matter paid in WAX, see config/premium.php
Schedule::command('xgp:wax:check')
    ->everyMinute()
    ->when(static fn (): bool => (string) config('premium.wax.account') !== '')
    ->withoutOverlapping(5);

// universes whose season has ended close (see xgp:instance:create --ends)
Schedule::command('xgp:instance:close-ended')
    ->everyFiveMinutes()
    ->withoutOverlapping(15);

// the game tick of every universe: fleets, statistics, cleanup, bots; page
// views leave the heavy part to it while it runs
// each universe ticks in a process of its own and is locked while it does:
// a universe still busy from the minute before holds up no other, so no
// overlap guard here, and in the background so the other commands go on
Schedule::command('xgp:tick')
    ->everyMinute()
    ->runInBackground();

// announcements to all players by mail, a part every minute; in the
// background, a slow mail server holds up nothing else
Schedule::command('xgp:announcements:send')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground();

// every database to the other server, see config/offsite.php
Schedule::command('xgp:backup:run')
    ->dailyAt((string) config('offsite.time'))
    ->when(static fn (): bool => (string) config('offsite.repository') !== '')
    ->withoutOverlapping(360);

// ... and made up for when the server was down then or a deployment ended it
Schedule::command('xgp:backup:run --missed')
    ->hourlyAt(47)
    ->when(static fn (): bool => (string) config('offsite.repository') !== '')
    ->withoutOverlapping(50);

// closed universes after XGP_ARCHIVE_AFTER_DAYS: dumped to the backup server,
// then their database dropped, see config/instances.php
Schedule::command('xgp:instance:archive --due')
    ->dailyAt('04:47')
    ->when(static fn (): bool => (int) config('instances.archive_after_days') > 0 && (string) config('offsite.repository') !== '')
    ->withoutOverlapping(360);

// the errors of every universe: a mail to the operators once a kind of
// error piles up (XGP_ERRORS_MAIL), see config/operators.php
Schedule::command('xgp:errors:notify')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);

// signs of multiple accounts, pushing and scripts for the admin, see config/cheats.php
Schedule::command('xgp:cheat:scan')
    ->hourly()
    ->withoutOverlapping(55);
