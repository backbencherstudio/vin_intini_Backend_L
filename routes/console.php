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
// Scheduled here only: a second entry (it once also lived in routes/channels.php) emails every member twice.
Schedule::command('account:send-deletion-reminders')->dailyAt('10:00')->timezone('America/New_York')->withoutOverlapping();
Schedule::command('accounts:purge-closed')->dailyAt('03:00')->withoutOverlapping();

// Weekly "your profile was viewed by N people" digest, like LinkedIn.
Schedule::command('profile-views:send-weekly-digest')->weeklyOn(1, '09:00')->timezone('America/New_York')->withoutOverlapping();

// Billing: a missed Stripe webhook must not leave a subscription "active" after its paid period.
Schedule::command('subscriptions:reconcile')->hourly()->withoutOverlapping();
// ...and a lost invoice.paid webhook must not leave a renewal out of billing history and revenue.
Schedule::command('subscriptions:reconcile --invoices')->dailyAt('04:00')->withoutOverlapping();
