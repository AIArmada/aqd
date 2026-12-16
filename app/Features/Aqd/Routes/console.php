<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function (): void {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('charges:generate-due')->dailyAt('08:00');
Schedule::command('occurrences:generate-due')->hourly();
Schedule::command('obligations:resume-due-pauses')->hourly();
Schedule::command('reminders:send-due')->dailyAt('08:00');
Schedule::command('support-access:expire')->everyMinute();
Schedule::command('evidence:dispose-detached')->everyMinute();
Schedule::command('evidence:reconcile-uploads')->everyMinute();
Schedule::command('exports:expire')->everyMinute();
