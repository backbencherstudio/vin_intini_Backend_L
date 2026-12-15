<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Models\AdCampaign;
use App\Models\ContactUs;
use App\Models\Group;
use App\Models\IndustryJobPost;
use App\Models\IndustryProduct;
use App\Models\LoginActivity;
use App\Models\ModerationAppeal;
use App\Models\Post;
use App\Models\Publication;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserReport;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The admin home: what needs attention now, how the platform is doing over a chosen
 * range (compared with the range before it), and what just happened. Every figure is
 * read from the live tables; nothing is estimated.
 */
class AdminDashboardController extends Controller
{
    /** Range presets: how far back, and how the charts are bucketed. */
    private const RANGES = [
        '7d' => ['days' => 7, 'bucket' => 'day', 'label' => 'Last 7 days'],
        '30d' => ['days' => 30, 'bucket' => 'day', 'label' => 'Last 30 days'],
        '90d' => ['days' => 90, 'bucket' => 'week', 'label' => 'Last 90 days'],
        '12m' => ['months' => 12, 'bucket' => 'month', 'label' => 'Last 12 months'],
    ];

    private const LIVE_SUBSCRIPTION_STATUSES = ['active', 'trialing'];

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'range' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', array_keys(self::RANGES))],
        ]);

        $rangeKey = $validated['range'] ?? '30d';
        $preset = self::RANGES[$rangeKey];
        $zone = $this->displayZone($request);

        // Ranges end today and are cut at local midnight, so "today" means the admin's today.
        $now = CarbonImmutable::now($zone);
        $to = $now->endOfDay();
        $from = isset($preset['months'])
            ? $now->startOfMonth()->subMonths($preset['months'] - 1)
            : $now->startOfDay()->subDays($preset['days'] - 1);
        $previousTo = $from->subSecond();
        $previousFrom = isset($preset['months'])
            ? $from->subMonths($preset['months'])
            : $from->subDays($preset['days']);

        $buckets = $this->buckets($from, $to, $preset['bucket']);

        return response()->json([
            'success' => true,
            'data' => [
                'range' => [
                    'key' => $rangeKey,
                    'label' => $preset['label'],
                    'bucket' => $preset['bucket'],
                    'from' => $from->toIso8601String(),
                    'to' => $to->toIso8601String(),
                    'previous_from' => $previousFrom->toIso8601String(),
                    'previous_to' => $previousTo->toIso8601String(),
                    'timezone' => $zone,
                ],
                'generated_at' => now()->toIso8601String(),
                'currency' => 'USD',
                'attention' => $this->attention(),
                'kpis' => $this->kpis($from, $to, $previousFrom, $previousTo, $buckets),
                'revenue_trend' => $this->revenueTrend($from, $to, $buckets),
                'member_trend' => $this->memberTrend($from, $to, $buckets),
                'membership' => $this->membership(),
                'subscriptions' => $this->subscriptionHealth($from, $to),
                'content' => $this->content($from, $to),
                'recent_payments' => $this->recentPayments(),
                'activity' => $this->activity(),
            ],
        ], 200);
    }

    /* ------------------------------------------------------------------ */
    /* Needs attention */
    /* ------------------------------------------------------------------ */

    /**
     * Work queues an admin should clear, most urgent first. Every item is listed even at
     * zero, so "all clear" is something the admin can see rather than assume.
     *
     * @return list<array<string, mixed>>
     */
    private function attention(): array
    {
        $openReports = UserReport::whereIn('status', UserReport::OPEN_STATUSES);

        return [
            [
                'key' => 'open_reports',
                'label' => 'Open safety reports',
                'count' => (clone $openReports)->count(),
                'detail' => $this->plural((clone $openReports)->whereNull('assigned_to')->count(), 'unassigned'),
                'tone' => 'critical',
                'link' => '/dashboard/safety-reports',
            ],
            [
                'key' => 'appeals',
                'label' => 'Appeals to decide',
                'count' => ModerationAppeal::where('status', ModerationAppeal::STATUS_PENDING)->count(),
                'detail' => 'Members asking to restore removed content',
                'tone' => 'warning',
                'link' => '/dashboard/safety-reports?tab=appeals',
            ],
            [
                'key' => 'past_due',
                'label' => 'Payments past due',
                'count' => Subscription::where('status', 'past_due')->count(),
                'detail' => 'Renewal failed; access stays on during the grace period',
                'tone' => 'warning',
                'link' => '/dashboard/subscription/overview?status=past_due',
            ],
            [
                'key' => 'deletion_requests',
                'label' => 'Accounts closing',
                'count' => $this->members(null)->onlyTrashed()->whereNull('users.purged_at')->count(),
                'detail' => 'Still within the grace period, can be restored',
                'tone' => 'info',
                'link' => '/dashboard/user-management/deletion-requests',
            ],
            [
                'key' => 'unread_messages',
                'label' => 'Unread contact messages',
                'count' => ContactUs::unread()->count(),
                'detail' => 'From the public contact form',
                'tone' => 'info',
                'link' => '/dashboard/contact-messages',
            ],
            [
                'key' => 'incomplete_signups',
                'label' => 'Unfinished sign-ups',
                'count' => $this->members(false)->count(),
                'detail' => 'Created an account but never finished their profile',
                'tone' => 'info',
                'link' => '/dashboard/user-management/users?status=incomplete',
            ],
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Headline numbers */
    /* ------------------------------------------------------------------ */

    /**
     * @param  list<array{start: CarbonImmutable, end: CarbonImmutable, label: string}>  $buckets
     * @return array<string, mixed>
     */
    private function kpis(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $previousFrom, CarbonImmutable $previousTo, array $buckets): array
    {
        $revenue = $this->revenueBetween($from, $to);
        $previousRevenue = $this->revenueBetween($previousFrom, $previousTo);

        $newMembers = $this->members()->whereBetween('users.created_at', [$from->utc(), $to->utc()])->count();
        $previousNewMembers = $this->members()->whereBetween('users.created_at', [$previousFrom->utc(), $previousTo->utc()])->count();

        $activeMembers = $this->activeMembersBetween($from, $to);
        $previousActiveMembers = $this->activeMembersBetween($previousFrom, $previousTo);

        $totalMembers = $this->members()->count();
        $paidMembers = $this->members()
            ->whereHas('subscriptions', fn (Builder $q) => $q->grantingAccess()->where('platform', '!=', Subscription::PLATFORM_COMPLIMENTARY))
            ->count();

        $revenueSeries = array_map(fn (array $point): float => round($point['subscriptions'] + $point['ads'], 2), $this->revenueTrend($from, $to, $buckets));
        $memberSeries = array_map(fn (array $point): int => $point['new_members'], $this->memberTrend($from, $to, $buckets));

        return [
            'revenue' => [
                'value' => round($revenue, 2),
                'previous' => round($previousRevenue, 2),
                'change_pct' => $this->change($revenue, $previousRevenue),
                'series' => $revenueSeries,
            ],
            'mrr' => [
                'value' => $this->monthlyRecurringRevenue(),
                'paying_subscriptions' => $this->payingSubscriptions()->count(),
            ],
            'new_members' => [
                'value' => $newMembers,
                'previous' => $previousNewMembers,
                'change_pct' => $this->change($newMembers, $previousNewMembers),
                'series' => $memberSeries,
            ],
            'active_members' => [
                'value' => $activeMembers,
                'previous' => $previousActiveMembers,
                'change_pct' => $this->change($activeMembers, $previousActiveMembers),
                'share_pct' => $totalMembers > 0 ? round($activeMembers / $totalMembers * 100, 1) : 0.0,
            ],
            'paid_members' => [
                'value' => $paidMembers,
                'total_members' => $totalMembers,
                'share_pct' => $totalMembers > 0 ? round($paidMembers / $totalMembers * 100, 1) : 0.0,
            ],
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Trends */
    /* ------------------------------------------------------------------ */

    /**
     * Net revenue (after refunds) per bucket, split into subscriptions and ads.
     *
     * @param  list<array{start: CarbonImmutable, end: CarbonImmutable, label: string}>  $buckets
     * @return list<array<string, mixed>>
     */
    private function revenueTrend(CarbonImmutable $from, CarbonImmutable $to, array $buckets): array
    {
        $rows = Transaction::earning()
            ->whereBetween('paid_at', [$from->utc(), $to->utc()])
            ->get(['paid_at', 'ad_campaign_id', DB::raw(Transaction::NET_AMOUNT.' as net')]);

        $points = array_map(fn (array $bucket): array => [
            'label' => $bucket['label'],
            'start' => $bucket['start']->toIso8601String(),
            'end' => $bucket['end']->toIso8601String(),
            'subscriptions' => 0.0,
            'ads' => 0.0,
        ], $buckets);

        foreach ($rows as $row) {
            $index = $this->bucketIndex($buckets, CarbonImmutable::parse($row->paid_at)->setTimezone($from->getTimezone()));
            if ($index === null) {
                continue;
            }
            $points[$index][$row->ad_campaign_id ? 'ads' : 'subscriptions'] += (float) $row->net;
        }

        return array_map(function (array $point): array {
            $point['subscriptions'] = round($point['subscriptions'], 2);
            $point['ads'] = round($point['ads'], 2);

            return $point;
        }, $points);
    }

    /**
     * New members per bucket, and the running total of members at the end of each bucket.
     *
     * @param  list<array{start: CarbonImmutable, end: CarbonImmutable, label: string}>  $buckets
     * @return list<array<string, mixed>>
     */
    private function memberTrend(CarbonImmutable $from, CarbonImmutable $to, array $buckets): array
    {
        $joined = $this->members()
            ->whereBetween('users.created_at', [$from->utc(), $to->utc()])
            ->pluck('users.created_at');

        $points = array_map(fn (array $bucket): array => [
            'label' => $bucket['label'],
            'start' => $bucket['start']->toIso8601String(),
            'end' => $bucket['end']->toIso8601String(),
            'new_members' => 0,
            'total_members' => 0,
        ], $buckets);

        foreach ($joined as $createdAt) {
            $index = $this->bucketIndex($buckets, CarbonImmutable::parse($createdAt)->setTimezone($from->getTimezone()));
            if ($index !== null) {
                $points[$index]['new_members']++;
            }
        }

        $running = $this->members()->where('users.created_at', '<', $from->utc())->count();
        foreach ($points as $i => $point) {
            $running += $point['new_members'];
            $points[$i]['total_members'] = $running;
        }

        return $points;
    }

    /* ------------------------------------------------------------------ */
    /* Members, subscriptions, content */
    /* ------------------------------------------------------------------ */

    /**
     * Who is on which plan right now. A company page counts as Industry Pro, as on the
     * user pages; complimentary plans are shown inside their tier and also on their own.
     *
     * @return array<string, int>
     */
    private function membership(): array
    {
        $liveSubscription = fn (?string $planType = null) => function (Builder $q) use ($planType): void {
            $q->grantingAccess();
            if ($planType !== null) {
                $q->whereHas('plan', fn (Builder $p) => $p->where('plan_type', $planType));
            }
        };

        $industry = $this->members()
            ->where(fn (Builder $q) => $q->whereHas('industry')->orWhereHas('subscriptions', $liveSubscription('industry')))
            ->count();
        $premium = $this->members()
            ->whereDoesntHave('industry')
            ->whereDoesntHave('subscriptions', $liveSubscription('industry'))
            ->whereHas('subscriptions', $liveSubscription('premium'))
            ->count();
        $total = $this->members()->count();

        return [
            'total' => $total,
            'basic' => max(0, $total - $industry - $premium),
            'premium' => $premium,
            'industry' => $industry,
            'complimentary' => $this->members()
                ->whereHas('subscriptions', fn (Builder $q) => $q->grantingAccess()->where('platform', Subscription::PLATFORM_COMPLIMENTARY))
                ->count(),
            'suspended' => $this->members()->where('is_suspended', true)->count(),
        ];
    }

    /**
     * @return array<string, int|float>
     */
    private function subscriptionHealth(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $paying = $this->payingSubscriptions();
        $range = [$from->utc(), $to->utc()];

        return [
            'active' => (clone $paying)->count(),
            'renewing' => (clone $paying)->where('cancel_at_period_end', false)->count(),
            'canceling' => (clone $paying)->where('cancel_at_period_end', true)->count(),
            'past_due' => Subscription::where('status', 'past_due')->count(),
            'complimentary' => Subscription::grantingAccess()->where('platform', Subscription::PLATFORM_COMPLIMENTARY)->count(),
            'started' => Subscription::where('platform', '!=', Subscription::PLATFORM_COMPLIMENTARY)
                ->whereBetween('created_at', $range)->count(),
            'ended' => Subscription::where('platform', '!=', Subscription::PLATFORM_COMPLIMENTARY)
                ->whereIn('status', ['canceled', 'expired'])
                ->whereBetween('ends_at', $range)->count(),
            'refunded' => round((float) Transaction::inReportingCurrency()
                ->where('refunded_amount', '>', 0)
                ->whereBetween('refunded_at', $range)
                ->sum('refunded_amount'), 2),
        ];
    }

    /**
     * What members are publishing: totals live now, and how many were added in the range.
     *
     * @return list<array<string, mixed>>
     */
    private function content(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $range = [$from->utc(), $to->utc()];
        $item = fn (string $key, string $label, Builder $live, Builder $all, string $link): array => [
            'key' => $key,
            'label' => $label,
            'live' => (clone $live)->count(),
            'added' => (clone $all)->whereBetween($all->qualifyColumn('created_at'), $range)->count(),
            'link' => $link,
        ];

        return [
            $item('posts', 'Posts', Post::query()->whereNull('hidden_at'), Post::query(), '/dashboard/post-management'),
            $item('publications', 'Publications', Publication::query()->whereIn('status', ['active', 'published']), Publication::query(), '/dashboard/publications'),
            $item('jobs', 'Job posts', IndustryJobPost::query()->where('status', 'published'), IndustryJobPost::query(), '/dashboard/jobs'),
            $item('products', 'Products', IndustryProduct::query()->where('status', 'active'), IndustryProduct::query(), '/dashboard/psychology/biotechnology'),
            $item('groups', 'Groups', Group::query()->notSuspended(), Group::query(), '/dashboard/group-management'),
            $item('ads', 'Ad campaigns', AdCampaign::query()->where('status', 'active'), AdCampaign::query(), '/dashboard/advertisement/overview'),
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Feeds */
    /* ------------------------------------------------------------------ */

    /**
     * @return list<array<string, mixed>>
     */
    private function recentPayments(): array
    {
        return Transaction::with(['user:id,first_name,last_name,username,profile_image', 'plan:id,name', 'adCampaign.boostPackage:id,name'])
            ->whereIn('status', Transaction::SUCCESSFUL_STATUSES)
            ->whereNotNull('paid_at')
            ->latest('paid_at')
            ->take(7)
            ->get()
            ->map(fn (Transaction $tx): array => [
                'id' => $tx->id,
                'member' => $this->person($tx->user),
                'kind' => $tx->ad_campaign_id ? 'ad' : 'subscription',
                'description' => $tx->ad_campaign_id
                    ? ($tx->adCampaign?->boostPackage?->name ?? 'Ad campaign')
                    : ($tx->plan?->name ?? 'Subscription'),
                'amount' => round((float) $tx->amount, 2),
                'refunded_amount' => round((float) $tx->refunded_amount, 2),
                'currency' => strtoupper((string) $tx->currency),
                'status' => $tx->status,
                'paid_at' => $tx->paid_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * The latest things that happened across the platform, newest first.
     *
     * @return list<array<string, mixed>>
     */
    private function activity(): array
    {
        $events = collect();

        $this->members()->with('profile:id,user_id,profession')
            ->latest('users.created_at')->take(6)
            ->get(['users.id', 'users.first_name', 'users.last_name', 'users.username', 'users.profile_image', 'users.created_at'])
            ->each(function (User $user) use ($events): void {
                $profession = $user->profile?->profession;
                $profession = is_array($profession) ? implode(', ', array_filter($profession)) : $profession;
                $events->push([
                    'id' => 'user_'.$user->id,
                    'type' => 'member_joined',
                    'title' => $this->name($user).' joined',
                    'detail' => $profession ?: 'New member',
                    'person' => $this->person($user),
                    'at' => $user->created_at,
                    'link' => '/dashboard/user-management/users/'.$user->id,
                ]);
            });

        Transaction::with(['user:id,first_name,last_name,username,profile_image', 'plan:id,name', 'adCampaign.boostPackage:id,name'])
            ->whereIn('status', Transaction::SUCCESSFUL_STATUSES)->whereNotNull('paid_at')
            ->latest('paid_at')->take(6)->get()
            ->each(function (Transaction $tx) use ($events): void {
                $isAd = (bool) $tx->ad_campaign_id;
                $events->push([
                    'id' => 'payment_'.$tx->id,
                    'type' => $isAd ? 'ad_purchased' : 'subscription_paid',
                    'title' => $this->name($tx->user).($isAd ? ' bought an ad' : ' paid for a plan'),
                    'detail' => sprintf('%s · $%s', $isAd ? ($tx->adCampaign?->boostPackage?->name ?? 'Ad campaign') : ($tx->plan?->name ?? 'Subscription'), number_format((float) $tx->amount, 2)),
                    'person' => $this->person($tx->user),
                    'at' => $tx->paid_at,
                    'link' => '/dashboard/transactions',
                ]);
            });

        UserReport::with('reporter:id,first_name,last_name,username,profile_image')
            ->latest()->take(5)->get()
            ->each(function (UserReport $report) use ($events): void {
                $events->push([
                    'id' => 'report_'.$report->id,
                    'type' => 'report_filed',
                    'title' => 'New report on a '.strtolower(UserReport::REPORTABLE_LABELS[$report->reportable_type] ?? 'item'),
                    'detail' => ucfirst(str_replace('_', ' ', (string) $report->reason)),
                    'person' => $this->person($report->reporter),
                    'at' => $report->created_at,
                    'link' => '/dashboard/safety-reports?report='.$report->id,
                ]);
            });

        Publication::with('creator:id,first_name,last_name,username,profile_image')
            ->latest()->take(4)->get()
            ->each(function (Publication $publication) use ($events): void {
                $events->push([
                    'id' => 'publication_'.$publication->id,
                    'type' => 'publication_added',
                    'title' => 'New publication',
                    'detail' => (string) $publication->title,
                    'person' => $this->person($publication->creator),
                    'at' => $publication->created_at,
                    'link' => '/dashboard/publications',
                ]);
            });

        IndustryJobPost::with('industry:id,name')
            ->latest()->take(4)->get()
            ->each(function (IndustryJobPost $job) use ($events): void {
                $events->push([
                    'id' => 'job_'.$job->id,
                    'type' => 'job_posted',
                    'title' => 'New job post',
                    'detail' => trim(($job->job_title ?: 'Job').($job->industry?->name ? ' · '.$job->industry->name : '')),
                    'person' => null,
                    'at' => $job->created_at,
                    'link' => '/dashboard/jobs',
                ]);
            });

        ContactUs::latest()->take(4)->get()
            ->each(function (ContactUs $contact) use ($events): void {
                $events->push([
                    'id' => 'contact_'.$contact->id,
                    'type' => 'contact_message',
                    'title' => 'Message from '.($contact->name ?: 'a visitor'),
                    'detail' => $contact->subject ?: 'Contact form',
                    'person' => null,
                    'at' => $contact->created_at,
                    'link' => '/dashboard/contact-messages',
                ]);
            });

        return $events
            ->filter(fn (array $event): bool => $event['at'] instanceof CarbonInterface)
            ->sortByDesc(fn (array $event) => $event['at']->getTimestamp())
            ->take(8)
            ->map(function (array $event): array {
                $event['at'] = $event['at']->toIso8601String();

                return $event;
            })
            ->values()
            ->all();
    }

    /* ------------------------------------------------------------------ */
    /* Helpers */
    /* ------------------------------------------------------------------ */

    /**
     * Members as the User Management pages count them: no admins; by default only those
     * who finished signing up (have a profile). Pass false for unfinished sign-ups, null for both.
     */
    private function members(?bool $onboarded = true): Builder
    {
        return User::query()
            ->whereDoesntHave('roles', fn (Builder $q) => $q->where('name', 'admin'))
            ->where('users.email', '!=', 'admin@gmail.com')
            ->when($onboarded === true, fn (Builder $q) => $q->has('profile'))
            ->when($onboarded === false, fn (Builder $q) => $q->doesntHave('profile'));
    }

    private function payingSubscriptions(): Builder
    {
        return Subscription::query()
            ->whereIn('subscriptions.status', self::LIVE_SUBSCRIPTION_STATUSES)
            ->where('subscriptions.platform', '!=', Subscription::PLATFORM_COMPLIMENTARY)
            ->where(fn (Builder $q) => $q->whereNull('subscriptions.ends_at')->orWhere('subscriptions.ends_at', '>', now()));
    }

    /** What live, renewing subscriptions bill per month (yearly plans spread over 12), as on the Subscription page. */
    private function monthlyRecurringRevenue(): float
    {
        return round((float) $this->payingSubscriptions()
            ->where('subscriptions.cancel_at_period_end', false)
            ->join('plans', 'plans.id', '=', 'subscriptions.plan_id')
            ->sum(DB::raw("CASE WHEN plans.billing_cycle = 'yearly' THEN plans.billing_rate / 12 ELSE plans.billing_rate END")), 2);
    }

    private function revenueBetween(CarbonImmutable $from, CarbonImmutable $to): float
    {
        return (float) Transaction::earning()
            ->whereBetween('paid_at', [$from->utc(), $to->utc()])
            ->sum(DB::raw(Transaction::NET_AMOUNT));
    }

    /** Members who signed in at least once in the range. */
    private function activeMembersBetween(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return $this->members()
            ->whereIn('users.id', LoginActivity::query()
                ->where('status', 'Successful')
                ->whereBetween('login_at', [$from->utc(), $to->utc()])
                ->select('user_id'))
            ->count();
    }

    /**
     * Percentage change from the previous range; null when there is nothing to compare with.
     */
    private function change(int|float $current, int|float $previous): ?float
    {
        if ((float) $previous === 0.0) {
            return null;
        }

        return round(($current - $previous) / $previous * 100, 1);
    }

    /**
     * @return list<array{start: CarbonImmutable, end: CarbonImmutable, label: string}>
     */
    private function buckets(CarbonImmutable $from, CarbonImmutable $to, string $unit): array
    {
        $buckets = [];
        $cursor = $from;

        while ($cursor->lte($to)) {
            $end = match ($unit) {
                'month' => $cursor->endOfMonth(),
                'week' => $cursor->addDays(6)->endOfDay(),
                default => $cursor->endOfDay(),
            };
            if ($end->gt($to)) {
                $end = $to;
            }

            $buckets[] = [
                'start' => $cursor,
                'end' => $end,
                'label' => match ($unit) {
                    'month' => $cursor->format('M Y'),
                    default => $cursor->format('M j'),
                },
            ];

            $cursor = $end->addSecond()->startOfDay();
        }

        return $buckets;
    }

    /**
     * @param  list<array{start: CarbonImmutable, end: CarbonImmutable, label: string}>  $buckets
     */
    private function bucketIndex(array $buckets, CarbonImmutable $moment): ?int
    {
        foreach ($buckets as $i => $bucket) {
            if ($moment->betweenIncluded($bucket['start'], $bucket['end'])) {
                return $i;
            }
        }

        return null;
    }

    /** The admin's timezone (sent by the dashboard), else the billing display timezone. */
    private function displayZone(Request $request): string
    {
        $zone = $request->header('X-Timezone');

        return is_string($zone) && in_array($zone, \DateTimeZone::listIdentifiers(), true)
            ? $zone
            : (string) config('billing.display_timezone', config('app.timezone'));
    }

    private function name(?User $user): string
    {
        if (! $user) {
            return 'A member';
        }

        return trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->username ?: 'A member');
    }

    /**
     * @return array{id: int, name: string, avatar: ?string}|null
     */
    private function person(?User $user): ?array
    {
        if (! $user) {
            return null;
        }

        return [
            'id' => $user->id,
            'name' => $this->name($user),
            'avatar' => $user->profile_image_url,
        ];
    }

    private function plural(int $count, string $word): string
    {
        return $count === 0 ? 'All assigned' : $count.' '.$word;
    }
}
