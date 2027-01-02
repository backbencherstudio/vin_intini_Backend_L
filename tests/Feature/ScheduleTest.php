<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;

/**
 * Commands that email members must be scheduled exactly once, or every member gets
 * the same email twice.
 */
test('member-facing scheduled commands are registered once', function (string $command): void {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event): bool => str_contains((string) $event->command, $command));

    expect($events)->toHaveCount(1);
})->with([
    'deletion reminders' => ['account:send-deletion-reminders'],
    'purge closed accounts' => ['accounts:purge-closed'],
    'data retention pruning' => ['model:prune'],
    'member alert digests' => ['member-alerts:send-weekly'],
]);
