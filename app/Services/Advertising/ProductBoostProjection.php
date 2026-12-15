<?php

namespace App\Services\Advertising;

use App\Enums\AdCampaignStatus;
use App\Models\AdCampaign;
use App\Models\IndustryProduct;
use App\Models\Publication;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ProductBoostProjection
{
    /**
     * Recalculate and project the boosted state, expiration, and priority score
     * of an IndustryProduct from all of its eligible active campaigns.
     */
    public static function projectFor(?IndustryProduct $product): void
    {
        if (! $product instanceof IndustryProduct) {
            return;
        }

        $now = now();

        $activeCampaigns = AdCampaign::where('boostable_type', IndustryProduct::class)
            ->where('boostable_id', $product->id)
            ->where('status', AdCampaignStatus::ACTIVE)
            ->whereNotNull('ends_at')
            ->where('ends_at', '>', $now)
            ->with('boostPackage')
            ->get();

        // Only campaigns whose placements include product feed (or legacy empty/marketplace placements)
        // promote the product in the Product Feed listing.
        $productFeedCampaigns = $activeCampaigns->filter(function (AdCampaign $campaign): bool {
            $placements = $campaign->placements;
            if (! is_array($placements) || $placements === []) {
                return true;
            }

            return count(array_intersect($placements, ['product_feed', 'industry_product_feed', 'marketplace'])) > 0;
        });

        if ($productFeedCampaigns->isEmpty()) {
            $product->update([
                'is_boosted' => false,
                'boost_expires_at' => null,
                'boost_score' => 0,
            ]);

            return;
        }

        [$runningCampaigns, $maxEndsAt] = self::runningChain($productFeedCampaigns, $now);

        if ($runningCampaigns->isEmpty()) {
            $product->update([
                'is_boosted' => false,
                'boost_expires_at' => null,
                'boost_score' => 0,
            ]);

            return;
        }

        $maxScore = $runningCampaigns->map(fn ($campaign) => $campaign->boostPackage?->priority_weight ?? 1)->max();

        $product->update([
            'is_boosted' => true,
            'boost_expires_at' => $maxEndsAt,
            'boost_score' => $maxScore,
        ]);
    }

    /**
     * Recalculate and project the boosted state, expiration, and priority score
     * of a Publication from all of its eligible active campaigns.
     */
    public static function projectForPublication(?Publication $publication): void
    {
        if (! $publication instanceof Publication) {
            return;
        }

        $now = now();

        $activeCampaigns = AdCampaign::where('boostable_type', Publication::class)
            ->where('boostable_id', $publication->id)
            ->where('status', AdCampaignStatus::ACTIVE)
            ->whereNotNull('ends_at')
            ->where('ends_at', '>', $now)
            ->with('boostPackage')
            ->get();

        if ($activeCampaigns->isEmpty()) {
            $publication->update([
                'is_boosted' => false,
                'boost_expires_at' => null,
                'boost_score' => 0,
            ]);

            return;
        }

        [$runningCampaigns, $maxEndsAt] = self::runningChain($activeCampaigns, $now);

        if ($runningCampaigns->isEmpty()) {
            $publication->update([
                'is_boosted' => false,
                'boost_expires_at' => null,
                'boost_score' => 0,
            ]);

            return;
        }

        $maxScore = $runningCampaigns->map(fn ($campaign) => $campaign->boostPackage?->priority_weight ?? 1)->max();

        $publication->update([
            'is_boosted' => true,
            'boost_expires_at' => $maxEndsAt,
            'boost_score' => $maxScore ?: 100,
        ]);
    }

    /**
     * The campaigns running now (a boost bought while another runs is queued and starts later),
     * and when the boost ends: the last end of the running campaigns, carried on through every
     * queued campaign that starts by then, so a queue of boosts reads as one unbroken boost.
     *
     * @param  Collection<int, AdCampaign>  $campaigns
     * @return array{0: Collection<int, AdCampaign>, 1: Carbon|null}
     */
    private static function runningChain(Collection $campaigns, Carbon $now): array
    {
        $running = $campaigns->filter(fn (AdCampaign $campaign): bool => $campaign->starts_at === null || $campaign->starts_at->lessThanOrEqualTo($now));

        if ($running->isEmpty()) {
            return [$running, null];
        }

        $endsAt = $running->max('ends_at');

        $queued = $campaigns
            ->reject(fn (AdCampaign $campaign): bool => $running->contains($campaign))
            ->sortBy(fn (AdCampaign $campaign): int => $campaign->starts_at->getTimestamp());

        foreach ($queued as $campaign) {
            if ($campaign->starts_at->lessThanOrEqualTo($endsAt) && $campaign->ends_at->greaterThan($endsAt)) {
                $endsAt = $campaign->ends_at;
            }
        }

        return [$running->values(), $endsAt];
    }
}
