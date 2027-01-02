<?php

declare(strict_types=1);

namespace App\Services\Social;

use App\Enums\PlanFeature;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserBlock;
use App\Models\UserProfileView;
use App\Notifications\ProfileViewedNotification;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * "Who viewed your profile", the way LinkedIn does it.
 *
 * - Every member sees how many people viewed their profile: members on a plan with
 *   Profile Views & Insights pick the last 7, 30 or 90 days, everyone else sees the last
 *   7 days.
 * - Only a member whose active plan includes Profile Views & Insights sees who they were.
 *   As on LinkedIn, the plan shows them even while the member browses privately.
 * - Viewers choose how they appear (Settings > Privacy > Profile viewing options):
 *   their name and headline, their headline only, or fully private. The choice is stored
 *   with each visit, so changing it later never unmasks an earlier visit.
 * - The profile owner is notified: by name when their plan shows viewers and the viewer
 *   is visible, otherwise with an anonymous "Someone viewed your profile" teaser.
 */
class ProfileViews
{
    public const PERIOD_DAYS = 90;

    /** The periods a member on a plan with profile insights can choose. */
    public const PERIOD_OPTIONS = [7, 30, 90];

    /** The only period a member without profile insights sees. */
    public const FREE_PERIOD_DAYS = 7;

    /** Periods up to this many days are charted per day, longer ones per week. */
    public const DAILY_TREND_MAX_DAYS = 30;

    public const MODE_FULL = 'full';

    public const MODE_SEMI_PRIVATE = 'semi_private';

    public const MODE_PRIVATE = 'private';

    public const MODES = [self::MODE_FULL, self::MODE_SEMI_PRIVATE, self::MODE_PRIVATE];

    /** "Viewed your profile" alerts a member on a plan with profile insights gets per day, at most. */
    public const ALERTS_PER_DAY = 10;

    /** 13 weeks (91 days) cover the whole 90-day period in the chart. */
    public const TREND_WEEKS = 13;

    /**
     * Note that $viewer opened $profile and let the owner know about a new visitor.
     * Repeat visits on the same day only bump the counter and notify nobody.
     * Your own visits, admins (moderation) and members who blocked each other are not counted.
     */
    public function record(User $viewer, User $profile): void
    {
        if ($viewer->id === $profile->id || $viewer->hasRole('admin')) {
            return;
        }

        if (UserBlock::isBlockedBetween($viewer->id, $profile->id)) {
            return;
        }

        $now = now();
        $mode = $this->modeOf($viewer);
        $headline = $mode === self::MODE_SEMI_PRIVATE ? $this->headlineOf($viewer) : null;

        $firstVisitToday = ! UserProfileView::query()
            ->where('profile_user_id', $profile->id)
            ->where('viewer_id', $viewer->id)
            ->whereDate('viewed_on', $now->toDateString())
            ->exists();

        UserProfileView::query()->upsert(
            [[
                'profile_user_id' => $profile->id,
                'viewer_id' => $viewer->id,
                'viewed_on' => $now->toDateString(),
                'view_count' => 1,
                'last_viewed_at' => $now,
                'viewer_mode' => $mode,
                'viewer_headline' => $headline,
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['profile_user_id', 'viewer_id', 'viewed_on'],
            [
                'view_count' => DB::raw('view_count + 1'),
                'last_viewed_at' => $now,
                'viewer_mode' => $mode,
                'viewer_headline' => $headline,
                'updated_at' => $now,
            ],
        );

        // The cache lock makes this atomic: two tabs opening the profile at once notify once.
        $notifyLock = "profile-views:notified:{$profile->id}:{$viewer->id}:{$now->toDateString()}";

        if ($firstVisitToday && Cache::add($notifyLock, true, now()->addDay())) {
            $this->notifyOwner($viewer, $profile, $mode, $headline);
        }
    }

    /**
     * Whether the member's current plan lets them see who viewed their profile.
     */
    public function canSeeViewers(User $member): bool
    {
        return $member->subscriptions()
            ->grantingAccess()
            ->with('plan')
            ->get()
            ->contains(fn (Subscription $subscription): bool => $subscription->allows(PlanFeature::PROFILE_VIEWS_INSIGHTS));
    }

    /**
     * The periods (in days) the member can choose, longest last.
     *
     * @return list<int>
     */
    public function periodOptions(bool $hasInsights): array
    {
        return $hasInsights ? self::PERIOD_OPTIONS : [self::FREE_PERIOD_DAYS];
    }

    /**
     * Viewers over the period for the chart, oldest first: one point per day for periods of
     * up to DAILY_TREND_MAX_DAYS days (today last), otherwise one per Monday–Sunday week.
     *
     * @return array{unit: string, points: list<array{start: string, end: string, viewers: int}>}
     */
    public function trend(User $member, int $days): array
    {
        if ($days > self::DAILY_TREND_MAX_DAYS) {
            return [
                'unit' => 'week',
                'points' => array_map(fn (array $week): array => [
                    'start' => $week['week_start'],
                    'end' => $week['week_end'],
                    'viewers' => $week['viewers'],
                ], $this->weeklyViewers($member)),
            ];
        }

        $start = today()->subDays($days - 1);

        $counts = $this->visits($member, $days + 1)
            ->where('viewed_on', '>=', $start->toDateString())
            ->selectRaw('DATE(viewed_on) as day, COUNT(DISTINCT viewer_id) as viewers')
            ->groupByRaw('DATE(viewed_on)')
            ->pluck('viewers', 'day');

        return [
            'unit' => 'day',
            'points' => collect(range(0, $days - 1))
                ->map(function (int $offset) use ($start, $counts): array {
                    $day = $start->copy()->addDays($offset)->toDateString();

                    return ['start' => $day, 'end' => $day, 'viewers' => (int) ($counts[$day] ?? 0)];
                })
                ->all(),
        ];
    }

    /**
     * How many different people viewed the member's profile in the last $days days.
     */
    public function viewerCount(User $member, int $days = self::PERIOD_DAYS): int
    {
        return (int) $this->visits($member, $days)->distinct()->count('viewer_id');
    }

    /**
     * How many different people viewed the member's profile in the Monday–Sunday week that
     * starts on $weekStart (UTC dates). The weekly digest reports this number, so it always
     * equals one bar of the chart below.
     */
    public function viewerCountForWeek(User $member, CarbonInterface $weekStart): int
    {
        $start = $weekStart->copy()->startOfDay();

        return (int) $this->visits($member, (int) $start->diffInDays(now(), true) + 1)
            ->whereBetween('viewed_on', [$start->toDateString(), $start->copy()->addDays(6)->toDateString()])
            ->distinct()
            ->count('viewer_id');
    }

    /**
     * Monday of the current week (UTC), where the chart's last bar and a new digest week begin.
     */
    public function currentWeekStart(): CarbonInterface
    {
        return today()->startOfWeek(CarbonInterface::MONDAY);
    }

    /**
     * Viewers per Monday–Sunday week, oldest first, for the chart on the viewers page.
     * The last bar is the current week (it ends next Sunday); the one before it is the week
     * the latest Monday digest reported. Every week is present, empty ones as 0.
     *
     * @return list<array{week_start: string, week_end: string, viewers: int}>
     */
    public function weeklyViewers(User $member): array
    {
        $start = $this->currentWeekStart()->subWeeks(self::TREND_WEEKS - 1);

        $counts = $this->visits($member, (int) $start->diffInDays(now(), true) + 1)
            ->where('viewed_on', '>=', $start->toDateString())
            ->selectRaw('FLOOR(DATEDIFF(viewed_on, ?) / 7) as week_index, COUNT(DISTINCT viewer_id) as viewers', [$start->toDateString()])
            ->groupBy('week_index')
            ->pluck('viewers', 'week_index');

        return collect(range(0, self::TREND_WEEKS - 1))
            ->map(fn (int $week): array => [
                'week_start' => $start->copy()->addDays($week * 7)->toDateString(),
                'week_end' => $start->copy()->addDays($week * 7 + 6)->toDateString(),
                'viewers' => (int) ($counts[$week] ?? 0),
            ])
            ->all();
    }

    /**
     * The list rows, most recent first. Visible viewers are listed once, with their latest
     * visit; each private or headline-only visit is its own anonymous row, so it can never
     * be tied to the same person's visible visits.
     */
    public function entries(User $member, int $days = self::PERIOD_DAYS): Builder
    {
        $groupKey = "CASE WHEN viewer_mode = 'full' THEN CONCAT('u', viewer_id) ELSE CONCAT('a', id) END";

        return $this->visits($member, $days)
            ->selectRaw("{$groupKey} as entry_key")
            ->selectRaw('MAX(last_viewed_at) as last_viewed_at')
            ->selectRaw('MAX(viewer_id) as viewer_id')
            ->selectRaw('MAX(viewer_mode) as viewer_mode')
            ->selectRaw('MAX(viewer_headline) as viewer_headline')
            ->groupByRaw($groupKey)
            ->orderByDesc('last_viewed_at')
            ->orderByDesc('entry_key');
    }

    public function entryCount(User $member, int $days = self::PERIOD_DAYS): int
    {
        return DB::query()->fromSub($this->entries($member, $days)->reorder(), 'entries')->count();
    }

    public function modeOf(User $viewer): string
    {
        $mode = $viewer->profile?->profile_viewing_mode;

        return in_array($mode, self::MODES, true) ? $mode : self::MODE_FULL;
    }

    public function headlineOf(User $user): ?string
    {
        if (filled($user->title)) {
            return (string) $user->title;
        }

        $profession = $user->profile?->profession;

        if (is_array($profession)) {
            return implode(' | ', array_filter(array_map('strval', $profession))) ?: null;
        }

        return filled($profession) ? (string) $profession : null;
    }

    /**
     * Visits in the period by people the member may still see: suspended and closed
     * accounts, admins and anyone blocked either way are left out.
     */
    private function visits(User $member, int $days = self::PERIOD_DAYS): Builder
    {
        $blocked = UserBlock::blockedUserIdsFor($member->id);

        return UserProfileView::query()
            ->where('profile_user_id', $member->id)
            ->where('last_viewed_at', '>=', now()->subDays($days))
            ->when($blocked !== [], fn (Builder $query) => $query->whereNotIn('viewer_id', $blocked))
            ->whereHas('viewer', fn (Builder $query) => $query
                ->visibleToMembers()
                ->whereDoesntHave('roles', fn (Builder $roles) => $roles->where('name', 'admin')));
    }

    /**
     * LinkedIn-style alerts without flooding the bell. A member whose plan shows viewers hears
     * about every new viewer (up to a daily cap): by name, or anonymously when the viewer
     * browses privately. Anyone else gets at most one anonymous teaser a day that leads to
     * the viewers page and its upgrade prompt.
     */
    private function notifyOwner(User $viewer, User $profile, string $mode, ?string $headline): void
    {
        if (! $profile->isVisibleToMembers()) {
            return;
        }

        $anonymousHeadline = $mode === self::MODE_SEMI_PRIVATE ? $headline : null;

        if ($this->canSeeViewers($profile)) {
            $counterKey = "profile-views:alerts:{$profile->id}:".now()->toDateString();
            Cache::add($counterKey, 0, now()->addDay());

            if ((int) Cache::increment($counterKey) > self::ALERTS_PER_DAY) {
                return;
            }

            $profile->notify($mode === self::MODE_FULL
                ? ProfileViewedNotification::named($profile, $viewer)
                : ProfileViewedNotification::anonymous($profile, $anonymousHeadline));

            return;
        }

        if (Cache::add("profile-views:teaser:{$profile->id}", true, now()->addDay())) {
            $profile->notify(ProfileViewedNotification::anonymous($profile, $anonymousHeadline));
        }
    }
}
