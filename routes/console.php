<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('outbox:dispatch')->everyMinute()->withoutOverlapping();
Schedule::command('communications:recover-stale-processing')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('subscription:dispatch-trial-reminders')->dailyAt('01:15')->timezone('Asia/Kolkata')->withoutOverlapping();
Schedule::command('fleet:dispatch-asset-reminders')->dailyAt('02:30')->timezone('Asia/Kolkata')->withoutOverlapping();
Schedule::command('support:check-sla')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('subscription:evaluate-lifecycle --storage')->dailyAt('01:30')->timezone('Asia/Kolkata')->withoutOverlapping();
Schedule::command('subscription:apply-scheduled-changes')->dailyAt('01:45')->timezone('Asia/Kolkata')->withoutOverlapping();
Schedule::command('subscription:retry-invoice-emails')->dailyAt('02:00')->timezone('Asia/Kolkata')->withoutOverlapping();
Schedule::command('whatsapp:dispatch-reminders')->dailyAt('10:00')->timezone('Asia/Kolkata')->withoutOverlapping();
// Renewal reminder windows are not product-approved — do not invent a schedule (see PO decision package).

Schedule::command('tax:reset-transporter-declarations')
    ->yearlyOn(4, 1, '00:05')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping();

Schedule::command('ulip:archive-audit-logs')
    ->dailyAt('03:20')
    ->timezone('Asia/Kolkata')
    ->withoutOverlapping();

Schedule::command('ulip:sync-trip-tolls')
    ->hourly()
    ->withoutOverlapping()
    ->when(fn (): bool => (bool) config('ulip.fastag_auto_sync_enabled', false));
