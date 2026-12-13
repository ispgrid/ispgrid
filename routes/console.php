<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('radius:close-stale')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('nas:check-down')->everyTwoMinutes()->withoutOverlapping();
Schedule::command('notifications:dispatch')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('radius:prune')->dailyAt('03:30')->withoutOverlapping();
Schedule::command('customers:renewals')->everyMinute()->withoutOverlapping();
Schedule::command('payments:check-online')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('dashboard:snapshot-online')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('waha:check')->everyMinute()->withoutOverlapping()->runInBackground();
