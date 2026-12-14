<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Provider lines (multi-provider). Needs the Laravel scheduler (cron: * * * * * php artisan schedule:run).
Schedule::command('providers:health-check')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('providers:sync-catalogue')->everySixHours()->withoutOverlapping(360)
    ->when(fn () => (bool) config('services.xtream.catalogue.auto_sync', true));
Schedule::command('providers:prune-sessions')->daily();
