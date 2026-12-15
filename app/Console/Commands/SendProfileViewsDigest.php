<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Models\UserProfileView;
use App\Notifications\ProfileViewsDigestNotification;
use App\Services\Social\ProfileViews;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class SendProfileViewsDigest extends Command
{
    protected $signature = 'profile-views:send-weekly-digest';

    protected $description = 'Tell members how many people viewed their profile in the past week';

    public function handle(ProfileViews $views): int
    {
        $week = now()->format('o-W');
        $sent = 0;

        UserProfileView::query()
            ->where('last_viewed_at', '>=', now()->subDays(7))
            ->distinct()
            ->orderBy('profile_user_id')
            ->pluck('profile_user_id')
            ->chunk(200)
            ->each(function ($ownerIds) use ($views, $week, &$sent): void {
                User::query()
                    ->visibleToMembers()
                    ->whereKey($ownerIds->all())
                    ->get()
                    ->each(function (User $owner) use ($views, $week, &$sent): void {
                        $count = $views->viewerCount($owner, 7);

                        // Once per member per week, even if the schedule runs twice.
                        if ($count > 0 && Cache::add("profile-views:digest:{$owner->id}:{$week}", true, now()->addDays(8))) {
                            $owner->notify(new ProfileViewsDigestNotification($count));
                            $sent++;
                        }
                    });
            });

        $this->info("Sent {$sent} profile view digests.");

        return self::SUCCESS;
    }
}
