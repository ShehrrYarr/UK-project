<?php

use Illuminate\Support\Facades\Schedule;

// The live server needs "php artisan schedule:run" every minute; see docs/DECISIONS.md.
Schedule::command('online:tend')->everyMinute()->withoutOverlapping(5);
Schedule::command('kiosk:tend')->everyMinute()->withoutOverlapping(5);
Schedule::command('team:tend')->everyFiveMinutes()->withoutOverlapping(5);
Schedule::command('team:tend --tidy')->dailyAt('03:20')->withoutOverlapping(60);
