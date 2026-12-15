<?php

namespace App\Services\Advertising;

use App\Enums\AdCampaignStatus;
use App\Models\AdCampaign;
use App\Models\AdImpression;
use App\Models\Publication;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class FairPlayAdRotationService
{
    public function __construct(
        protected BoostSettingService $boostSettingService
    ) {}

    /**
     * Pick the optimal active ad campaign using Impression-Balancing Round-Robin
     * with anti-fatigue frequency capping and session deduplication.
     *
     * @param  array<int>  $excludeCampaignIds
     */
    public function resolveAdForFeed(
        string|array|null $adType = 'product',
        ?string $networkType = null,
        string $placement = 'newsfeed',
        array $excludeCampaignIds = [],
        ?int $userId = null,
        ?string $ipAddress = null,
        int $maxDailyImpressionsPerUser = 5,
        bool $bypassFrequencyCapping = false
    ): ?AdCampaign {
        $settings = $this->boostSettingService->getSettings();
        $newsfeedConfig = $settings['newsfeed_ads'] ?? [];

        if (! ($newsfeedConfig['enabled'] ?? true)) {
            return null;
        }

        $maxDailyImpressionsPerUser = (int) ($newsfeedConfig['max_daily_impressions_per_user'] ?? $maxDailyImpressionsPerUser);

        // Fetch active campaigns matching type and validity
        $query = AdCampaign::query()
            ->where('status', AdCampaignStatus::ACTIVE)
            ->whereNotNull('ends_at')
            ->where('ends_at', '>', now())
            // A boost bought while another of the same item runs is queued: it shows from its start.
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->with(['boostable', 'boostPackage', 'industry:id,created_by,name,slug,logo,tagline',
                // With closed accounts too, so that they can be recognised and left out.
                'industry.creator' => fn ($query) => $query->withTrashed(),
                'user' => fn ($query) => $query->withTrashed(),
            ]);

        if (! empty($adType)) {
            if (is_array($adType)) {
                $query->whereIn('ad_type', $adType);
            } else {
                $query->where('ad_type', $adType);
            }
        }

        if ($placement !== 'newsfeed' && ! empty($networkType) && $networkType !== 'both') {
            $query->where(function ($q) use ($networkType): void {
                $q->where('network_type', $networkType)
                    ->orWhere('network_type', 'both');
            });
        }

        /** @var Collection<int, AdCampaign> $campaigns */
        $campaigns = $query->get();

        if ($campaigns->isEmpty()) {
            return null;
        }

        // Filter valid candidates in-memory for database engine independence
        $eligibleCampaigns = $campaigns->filter(function (AdCampaign $campaign) use ($placement, $userId, $maxDailyImpressionsPerUser, $bypassFrequencyCapping): bool {
            // 1. Boostable entity must exist and be live/active
            if (! $campaign->boostable) {
                return false;
            }

            if ($campaign->boostable instanceof Publication) {
                if (! in_array((string) $campaign->boostable->status, Publication::LIVE_STATUSES, true)) {
                    return false;
                }
            } elseif (isset($campaign->boostable->status) && $campaign->boostable->status !== 'active') {
                return false;
            }

            // Suspended and closed accounts, and everything they made, are hidden: so are their ads.
            $owners = array_filter([$campaign->user, $campaign->industry?->creator]);
            if ($campaign->user === null || collect($owners)->contains(fn ($owner): bool => ! $owner->isVisibleToMembers())) {
                return false;
            }

            // 2. Placement matching
            if (! empty($campaign->placements) && is_array($campaign->placements)) {
                if (! in_array($placement, $campaign->placements, true)) {
                    return false;
                }
            }

            // 3. User Daily Frequency Capping (Anti-Fatigue)
            if (! $bypassFrequencyCapping && $userId !== null && $maxDailyImpressionsPerUser > 0) {
                $todayImpressionsCount = AdImpression::where('ad_campaign_id', $campaign->id)
                    ->where('user_id', $userId)
                    ->where('placement', $placement)
                    ->where('viewed_date', today())
                    ->count();

                $isOwner = (
                    (int) $campaign->user_id === $userId
                    || (int) ($campaign->industry?->created_by ?? 0) === $userId
                    || (int) ($campaign->boostable?->creator_id ?? 0) === $userId
                );

                if ($isOwner) {
                    $ownerDateKey = "owner_feed_preview_views_{$campaign->id}_{$userId}_".today()->toDateString();
                    $todayImpressionsCount = max($todayImpressionsCount, (int) Cache::get($ownerDateKey, 0));
                }

                if ($todayImpressionsCount >= $maxDailyImpressionsPerUser) {
                    return false;
                }
            }

            return true;
        });

        if ($eligibleCampaigns->isEmpty()) {
            return null;
        }

        // Track recently served ads per user/IP so consecutive reloads rotate active campaigns smoothly
        $userKey = $userId ? "user_{$userId}" : ($ipAddress ? 'ip_'.md5($ipAddress) : null);
        $cachedRecentIds = [];
        if ($userKey) {
            $typeKey = is_array($adType) ? implode('_', $adType) : ($adType ?? 'all');
            $recencyKey = "user_recent_ads_{$placement}_{$typeKey}_{$userKey}";
            $cachedRecentIds = Cache::get($recencyKey, []);
            if (! is_array($cachedRecentIds)) {
                $cachedRecentIds = [];
            }
            if ($excludeCampaignIds === [] && $cachedRecentIds !== []) {
                $excludeCampaignIds = $cachedRecentIds;
            }
        }

        // 4. Stream & Session Deduplication: Prioritize unseen campaigns to prevent back-to-back duplicate ads
        $candidates = $eligibleCampaigns;
        if ($excludeCampaignIds !== []) {
            $unseenCandidates = $eligibleCampaigns->whereNotIn('id', $excludeCampaignIds);
            if ($unseenCandidates->isNotEmpty()) {
                $candidates = $unseenCandidates;
            } elseif ($eligibleCampaigns->count() > 1) {
                // All eligible campaigns have been seen in this stream.
                // Apply sliding window exclusion: preserve chronological recency order,
                // exclude the most recently seen (N - 1) campaigns so consecutive batches rotate smoothly in round-robin.
                $uniqueRecent = array_values(array_reverse(array_unique(array_reverse($excludeCampaignIds))));
                $windowSize = max(1, $eligibleCampaigns->count() - 1);
                $recentExcluded = array_slice($uniqueRecent, -$windowSize);
                $slidingCandidates = $eligibleCampaigns->whereNotIn('id', $recentExcluded);

                if ($slidingCandidates->isNotEmpty()) {
                    $candidates = $slidingCandidates;
                } else {
                    $candidates = $eligibleCampaigns;
                }
            } else {
                $candidates = $eligibleCampaigns;
            }
        }

        // 5. Impression-Balancing Round-Robin algorithm
        $selectedCampaign = $candidates->sortBy(function (AdCampaign $campaign): int|float {
            $tierWeight = (int) ($campaign->boostPackage?->priority_weight ?? 1);
            $targetQuota = max($tierWeight * 1000, 1);
            $deliveredRatio = $campaign->total_impressions / $targetQuota;

            // Small jitter (0.0000 - 0.0100) breaks ties fairly across concurrent requests
            return $deliveredRatio + (random_int(0, 100) / 10000);
        })->first();

        if ($selectedCampaign && $userKey) {
            $mergedRecent = array_merge($cachedRecentIds, [$selectedCampaign->id]);
            $updatedRecentIds = array_values(array_reverse(array_unique(array_reverse($mergedRecent))));
            Cache::put($recencyKey, array_slice($updatedRecentIds, -20), now()->addHours(2));
        }

        return $selectedCampaign;
    }
}
