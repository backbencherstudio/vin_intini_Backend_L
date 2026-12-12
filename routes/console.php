<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function (): void {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('boost:clean-expired')->hourly();
Schedule::command('jobs:evaluate-deadlines')->hourly();

// Account closure: remind members 3 days before, then anonymise once the 30-day grace period ends.
Schedule::command('account:send-deletion-reminders')->dailyAt('09:00')->withoutOverlapping();
Schedule::command('accounts:purge-closed')->dailyAt('03:00')->withoutOverlapping();
