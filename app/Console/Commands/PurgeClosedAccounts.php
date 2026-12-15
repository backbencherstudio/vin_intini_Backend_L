<?php

namespace App\Console\Commands;

use App\Models\DeletedAccountLog;
use App\Models\User;
use App\Services\Account\AccountPurgeService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PurgeClosedAccounts extends Command
{
    protected $signature = 'accounts:purge-closed {--dry-run : List the accounts that are due without changing anything}';

    protected $description = 'Anonymise accounts whose deletion grace period has ended';

    public function handle(AccountPurgeService $purger): int
    {
        $due = $purger->dueQuery()->orderBy('id');
        $count = (clone $due)->count();

        if ($this->option('dry-run')) {
            $this->info("{$count} closed account(s) are due for purging.");
            (clone $due)->pluck('id')->each(fn (int $id) => $this->line(" - user #{$id}"));

            return self::SUCCESS;
        }

        $purged = 0;
        $failed = 0;

        // One account at a time: a failure (e.g. billing could not be stopped)
        // leaves that account for tomorrow and never blocks the others.
        $due->lazyById(100)->each(function (User $user) use ($purger, &$purged, &$failed): void {
            try {
                if ($purger->purge($user, 'grace_period_ended')) {
                    $purged++;
                }
            } catch (\Throwable $e) {
                $failed++;
                Log::error('Account purge failed', ['user_id' => $user->id, 'error' => $e->getMessage()]);
                $this->error("User #{$user->id}: {$e->getMessage()}");
            }
        });

        // Requests whose account is already gone (restored and re-requested, or removed by hand).
        $orphans = DeletedAccountLog::query()
            ->whereNotIn('user_id', User::withTrashed()->select('id'))
            ->delete();

        $this->info("Purged {$purged} account(s); {$failed} failed and will be retried on the next run. Cleared {$orphans} orphaned deletion request(s).");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
