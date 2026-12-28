<?php

namespace App\Services\Industry;

use App\Models\AdCampaign;
use App\Models\AdClick;
use App\Models\AdImpression;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * How one boost campaign has done: day by day, by where it was shown, and in total.
 */
class AdCampaignInsightsService
{
    /** The longest run of days the daily chart covers. */
    public const MAX_DAYS = 120;

    private const PLACEMENT_LABELS = [
        'newsfeed' => 'Newsfeed',
        'industry_product_feed' => 'Product feed',
        'product_feed' => 'Product feed',
        'publication_feed' => 'Publication feed',
        'marketplace' => 'Marketplace',
        'search' => 'Search',
    ];

    /**
     * @return array{
     *     summary: array<string, int|float|string|null>,
     *     daily: list<array{date: string, impressions: int, clicks: int}>,
     *     placements: list<array{placement: string, label: string, impressions: int, clicks: int, ctr: float, share: float}>
     * }
     */
    public function for(AdCampaign $campaign): array
    {
        $impressions = (int) AdImpression::where('ad_campaign_id', $campaign->id)->count();
        $clicks = (int) AdClick::where('ad_campaign_id', $campaign->id)->count();

        // A signed-in viewer is one person on every device; a guest is told apart by address.
        $reach = (int) AdImpression::where('ad_campaign_id', $campaign->id)
            ->selectRaw("COUNT(DISTINCT CASE WHEN user_id IS NOT NULL THEN CONCAT('u', user_id) ELSE CONCAT('i', COALESCE(ip_address, '')) END) AS reach")
            ->value('reach');

        $daily = $this->daily($campaign);
        $best = collect($daily)->sortByDesc('impressions')->first();
        $amountPaid = (float) $campaign->amount_paid;

        return [
            'summary' => [
                'impressions' => $impressions,
                'clicks' => $clicks,
                'reach' => $reach,
                'ctr' => $impressions > 0 ? round($clicks / $impressions * 100, 2) : 0.0,
                'amount_paid' => round($amountPaid, 2),
                'cost_per_click' => $clicks > 0 ? round($amountPaid / $clicks, 2) : null,
                'cost_per_thousand_impressions' => $impressions > 0 ? round($amountPaid / $impressions * 1000, 2) : null,
                'best_day' => $best && $best['impressions'] > 0 ? $best['date'] : null,
                'best_day_impressions' => $best ? $best['impressions'] : 0,
            ],
            'daily' => $daily,
            'placements' => $this->placements($campaign, $impressions),
        ];
    }

    /**
     * Every day from the start of the campaign to its end (or today, if it is still running),
     * with the days nothing happened shown as zero so the chart has no gaps.
     *
     * @return list<array{date: string, impressions: int, clicks: int}>
     */
    private function daily(AdCampaign $campaign): array
    {
        $today = CarbonImmutable::today();
        $start = CarbonImmutable::parse($campaign->starts_at ?? $campaign->created_at)->startOfDay();
        $end = $campaign->ends_at ? CarbonImmutable::parse($campaign->ends_at)->startOfDay() : $today;
        if ($end->greaterThan($today)) {
            $end = $today;
        }
        if ($start->greaterThan($end)) {
            return [];
        }
        if ($start->diffInDays($end) >= self::MAX_DAYS) {
            $start = $end->subDays(self::MAX_DAYS - 1);
        }

        $impressionsByDay = AdImpression::where('ad_campaign_id', $campaign->id)
            ->whereBetween('viewed_date', [$start->toDateString(), $end->toDateString()])
            ->selectRaw('DATE(viewed_date) AS day, COUNT(*) AS total')
            ->groupBy('day')
            ->pluck('total', 'day');

        $clicksByDay = AdClick::where('ad_campaign_id', $campaign->id)
            ->whereBetween('created_at', [$start, $end->endOfDay()])
            ->selectRaw('DATE(created_at) AS day, COUNT(*) AS total')
            ->groupBy('day')
            ->pluck('total', 'day');

        $days = [];
        for ($day = $start; $day->lessThanOrEqualTo($end); $day = $day->addDay()) {
            $key = $day->toDateString();
            $days[] = [
                'date' => $key,
                'impressions' => (int) ($impressionsByDay[$key] ?? 0),
                'clicks' => (int) ($clicksByDay[$key] ?? 0),
            ];
        }

        return $days;
    }

    /**
     * @return list<array{placement: string, label: string, impressions: int, clicks: int, ctr: float, share: float}>
     */
    private function placements(AdCampaign $campaign, int $totalImpressions): array
    {
        $impressions = AdImpression::where('ad_campaign_id', $campaign->id)
            ->selectRaw('placement, COUNT(*) AS total')
            ->groupBy('placement')
            ->pluck('total', 'placement');

        $clicks = AdClick::where('ad_campaign_id', $campaign->id)
            ->selectRaw('placement, COUNT(*) AS total')
            ->groupBy('placement')
            ->pluck('total', 'placement');

        return $impressions->keys()
            ->merge($clicks->keys())
            ->unique()
            ->map(function (string $placement) use ($impressions, $clicks, $totalImpressions): array {
                $seen = (int) ($impressions[$placement] ?? 0);
                $clicked = (int) ($clicks[$placement] ?? 0);

                return [
                    'placement' => $placement,
                    'label' => self::PLACEMENT_LABELS[$placement] ?? Str::headline($placement),
                    'impressions' => $seen,
                    'clicks' => $clicked,
                    'ctr' => $seen > 0 ? round($clicked / $seen * 100, 2) : 0.0,
                    'share' => $totalImpressions > 0 ? round($seen / $totalImpressions * 100, 1) : 0.0,
                ];
            })
            ->sortByDesc('impressions')
            ->values()
            ->all();
    }
}
