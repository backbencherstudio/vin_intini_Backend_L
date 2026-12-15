<?php

namespace App\Console\Commands;

use App\Enums\AdCampaignStatus;
use App\Models\AdCampaign;
use App\Models\IndustryProduct;
use App\Models\Publication;
use App\Notifications\CampaignAutoExpiredNotification;
use App\Notifications\CampaignPauseReminderNotification;
use App\Services\Advertising\BoostSettingService;
use App\Services\Advertising\ProductBoostProjection;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;

class CleanExpiredBoosts extends Command
{
    protected $signature = 'boost:clean-expired';

    protected $description = 'Clean expired ad boost campaigns, enforce 30-day pause policy, and clear free new releases';

    public function handle(BoostSettingService $boostSettings): int
    {
        $now = now();

        // 1. Mark expired active campaigns as completed
        $expiredCampaigns = AdCampaign::where('status', AdCampaignStatus::ACTIVE)
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', $now)
            ->with(['boostable'])
            ->get();

        $completedCampaignsCount = 0;
        foreach ($expiredCampaigns as $campaign) {
            $campaign->update([
                'status' => AdCampaignStatus::COMPLETED,
            ]);
            $completedCampaignsCount++;

            // Recalculate boost projection for the boostable target
            if ($campaign->boostable instanceof IndustryProduct) {
                ProductBoostProjection::projectFor($campaign->boostable);
            } elseif ($campaign->boostable instanceof Publication) {
                ProductBoostProjection::projectForPublication($campaign->boostable);
            } elseif ($campaign->boostable && method_exists($campaign->boostable, 'update')) {
                $hasOtherActive = AdCampaign::where('boostable_type', $campaign->boostable_type)
                    ->where('boostable_id', $campaign->boostable_id)
                    ->where('status', AdCampaignStatus::ACTIVE)
                    ->where('ends_at', '>', $now)
                    ->exists();

                if (! $hasOtherActive) {
                    $campaign->boostable->update([
                        'is_boosted' => false,
                    ]);
                }
            }
        }

        // 1b. A queued boost (bought while another boost of the same item ran) that has started
        // since the last run, after a gap (the earlier boost was paused): show it in the feeds.
        AdCampaign::where('status', AdCampaignStatus::ACTIVE)
            ->whereNotNull('starts_at')
            ->whereBetween('starts_at', [$now->copy()->subHours(3), $now])
            ->where('ends_at', '>', $now)
            ->with(['boostable'])
            ->get()
            ->each(function (AdCampaign $campaign): void {
                if ($campaign->boostable instanceof IndustryProduct) {
                    ProductBoostProjection::projectFor($campaign->boostable);
                } elseif ($campaign->boostable instanceof Publication) {
                    ProductBoostProjection::projectForPublication($campaign->boostable);
                }
            });

        // 2. Clear expired free new release perks on products
        $expiredNewReleasesCount = IndustryProduct::where('is_new_release', true)
            ->whereNotNull('new_release_expires_at')
            ->where('new_release_expires_at', '<=', $now)
            ->update([
                'is_new_release' => false,
            ]);

        // 3. Enforce 30-Day Enterprise Pause Policy on Paused Campaigns
        $pausePolicy = $boostSettings->getPausePolicy();
        $maxPauseDays = (int) ($pausePolicy['max_days'] ?? 30);
        $firstReminderDays = (int) ($pausePolicy['first_reminder_days'] ?? 27);
        $finalReminderDays = (int) ($pausePolicy['final_reminder_days'] ?? 29);

        $pausedCampaigns = AdCampaign::where('status', AdCampaignStatus::PAUSED)
            ->whereNotNull('paused_at')
            ->with(['user', 'boostable'])
            ->get();

        $autoExpiredPausedCount = 0;
        $remindersSentCount = 0;

        foreach ($pausedCampaigns as $campaign) {
            $pausedAt = $campaign->paused_at instanceof CarbonInterface
                ? $campaign->paused_at
                : Carbon::parse($campaign->paused_at);
            $pausedDays = (int) $pausedAt->diffInDays($now);

            // Auto-expire when reaching or exceeding max allowed pause duration (30 days)
            if ($pausedDays >= $maxPauseDays) {
                $campaign->update([
                    'status' => AdCampaignStatus::COMPLETED,
                    'paused_at' => null,
                ]);

                if ($campaign->boostable instanceof IndustryProduct) {
                    ProductBoostProjection::projectFor($campaign->boostable);
                }

                if ($campaign->user?->email) {
                    $campaign->user->notify(new CampaignAutoExpiredNotification($campaign, $maxPauseDays));
                }

                $autoExpiredPausedCount++;

                continue;
            }

            // Final 24-hour reminder (Day 29)
            if ($pausedDays >= $finalReminderDays && $campaign->paused_reminder_stage < 2) {
                $campaign->update(['paused_reminder_stage' => 2]);

                if ($campaign->user?->email) {
                    $daysRemaining = max(1, $maxPauseDays - $pausedDays);
                    $campaign->user->notify(new CampaignPauseReminderNotification($campaign, $daysRemaining, $maxPauseDays));
                }

                $remindersSentCount++;

                continue;
            }

            // First 3-day reminder (Day 27)
            if ($pausedDays >= $firstReminderDays && $campaign->paused_reminder_stage < 1) {
                $campaign->update(['paused_reminder_stage' => 1]);

                if ($campaign->user?->email) {
                    $daysRemaining = max(1, $maxPauseDays - $pausedDays);
                    $campaign->user->notify(new CampaignPauseReminderNotification($campaign, $daysRemaining, $maxPauseDays));
                }

                $remindersSentCount++;
            }
        }

        $this->info("Expired active boost campaigns completed: {$completedCampaignsCount}");
        $this->info("Expired free new releases cleared: {$expiredNewReleasesCount}");
        $this->info("Paused campaigns auto-expired (exceeded 30 days): {$autoExpiredPausedCount}");
        $this->info("Pause policy reminder emails sent: {$remindersSentCount}");

        return self::SUCCESS;
    }
}
