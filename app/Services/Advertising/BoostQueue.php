<?php

namespace App\Services\Advertising;

use App\Enums\AdCampaignStatus;
use App\Models\AdCampaign;
use App\Models\IndustryProduct;
use App\Models\Publication;
use Illuminate\Support\Carbon;

/**
 * Boosts of one item run one after another: a boost bought while another still runs starts when
 * that one ends (see ProductBoostPaymentService). When a boost is refunded, the boosts queued
 * behind it move up into the days it gave back, so the member keeps every day they paid for and
 * the refunded days are not boosted.
 */
class BoostQueue
{
    /**
     * Pull the boosts queued after a refunded one forward by the time it no longer uses.
     *
     * @param  Carbon|null  $refundedStartsAt  the refunded boost's start, read before it was cancelled
     * @param  Carbon|null  $refundedEndsAt  the refunded boost's end, read before it was cancelled
     */
    public static function closeGapAfterRefund(AdCampaign $refunded, ?Carbon $refundedStartsAt, ?Carbon $refundedEndsAt): void
    {
        if (! $refundedEndsAt instanceof Carbon || $refundedEndsAt->isPast()) {
            return;
        }

        // The refunded boost stops holding its place from now, or from its start if it was still queued.
        // Whole seconds, as stored: a fraction would leave the next boost starting a second from now,
        // so it would not count as running when the item's boost is projected right after this.
        $releasedFrom = $refundedStartsAt instanceof Carbon && $refundedStartsAt->isFuture() ? $refundedStartsAt : now()->startOfSecond();
        $releasedSeconds = (int) $releasedFrom->diffInSeconds($refundedEndsAt, true);

        if ($releasedSeconds <= 0) {
            return;
        }

        $queued = AdCampaign::query()
            ->where('boostable_type', $refunded->boostable_type)
            ->where('boostable_id', $refunded->boostable_id)
            ->whereKeyNot($refunded->getKey())
            ->where('status', AdCampaignStatus::ACTIVE)
            ->whereNotNull('starts_at')
            ->whereNotNull('ends_at')
            ->where('starts_at', '>=', $refundedEndsAt)
            ->orderBy('starts_at')
            ->get();

        if ($queued->isEmpty()) {
            return;
        }

        foreach ($queued as $campaign) {
            $campaign->update([
                'starts_at' => $campaign->starts_at->copy()->subSeconds($releasedSeconds),
                'ends_at' => $campaign->ends_at->copy()->subSeconds($releasedSeconds),
            ]);
        }

        $boostable = $refunded->boostable;

        if ($boostable instanceof IndustryProduct) {
            ProductBoostProjection::projectFor($boostable);
        } elseif ($boostable instanceof Publication) {
            ProductBoostProjection::projectForPublication($boostable);
        }
    }
}
