<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Connection;
use App\Models\User;
use App\Services\Social\ProfileViews;
use App\Services\Social\VerifiedBadges;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * "Who viewed your profile": the count for everyone, the list for members on a plan with
 * Profile Views & Insights. A member without one gets the last 7 days' count and an upgrade
 * prompt; a member on such a plan picks 7, 30 or 90 days (`days`), and sees who viewed
 * them even while browsing privately, as on LinkedIn. No viewer's identity leaves the
 * server for a member without the plan. Viewers who browse privately or show their
 * headline only appear as anonymous rows, without an id or username.
 */
class ProfileViewerController extends Controller
{
    public function __construct(private readonly ProfileViews $views) {}

    /**
     * The profile page calls this once when it opens. Views are recorded here and not when
     * profile data is fetched, because that data is also loaded by post menus, cache refreshes
     * and link prefetching, none of which mean the member looked at the profile.
     */
    public function store(Request $request, string $username): JsonResponse
    {
        $viewer = $request->user();
        $profile = User::query()->byIdentifier($username)->first();

        if (! $profile || $profile->isShieldedFrom($viewer)) {
            return response()->json(['success' => false, 'message' => 'User profile not found'], 404);
        }

        $this->views->record($viewer, $profile);

        return response()->json(['success' => true]);
    }

    public function index(Request $request): JsonResponse
    {
        $member = $request->user();
        $perPage = min(max((int) $request->input('per_page', 20), 1), 50);
        $page = max((int) $request->input('page', 1), 1);

        $canSee = $this->views->canSeeViewers($member);

        // A period the member may not choose falls back to the longest they may.
        $options = $this->views->periodOptions($canSee);
        $days = in_array($request->integer('days'), $options, true) ? $request->integer('days') : max($options);

        $total = $this->views->viewerCount($member, $days);

        $viewers = [];
        $hasMore = false;

        if ($canSee && $total > 0) {
            $viewers = $this->entriesPage($member, $days, $page, $perPage);
            $hasMore = $page * $perPage < $this->views->entryCount($member, $days);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'period_days' => $days,
                'period_options' => $options,
                'total_viewers' => $total,
                'can_view_viewers' => $canSee,
                'viewing_mode' => $this->views->modeOf($member),
                // Counts only, so every member gets the chart; sent with the first page alone.
                'trend' => $page === 1 ? $this->views->trend($member, $days) : null,
                // The older 90-day weekly chart, for app versions that read it.
                'weekly_viewers' => $page === 1 && $days === ProfileViews::PERIOD_DAYS ? $this->views->weeklyViewers($member) : null,
                'viewers' => $viewers,
                'page' => $page,
                'per_page' => $perPage,
                'has_more' => $hasMore,
            ],
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function entriesPage(User $member, int $days, int $page, int $perPage): array
    {
        $entries = $this->views->entries($member, $days)->forPage($page, $perPage)->get();

        $visibleIds = $entries
            ->filter(fn ($entry): bool => $entry->viewer_mode === ProfileViews::MODE_FULL)
            ->pluck('viewer_id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();

        $people = User::query()
            ->with('profile:id,user_id,profession')
            ->whereKey($visibleIds)
            ->get()
            ->keyBy('id');

        app(VerifiedBadges::class)->prime($visibleIds);
        $connectedIds = $this->connectedIds($member);

        return $entries
            ->map(function ($entry) use ($people, $connectedIds): ?array {
                $viewedAt = $entry->last_viewed_at ? Carbon::parse($entry->last_viewed_at)->toIso8601String() : null;

                if ($entry->viewer_mode !== ProfileViews::MODE_FULL) {
                    return $this->anonymousEntry($entry, $viewedAt);
                }

                $viewer = $people->get((int) $entry->viewer_id);

                if (! $viewer) {
                    return null;
                }

                return [
                    'key' => (string) $entry->entry_key,
                    'is_anonymous' => false,
                    'mode' => ProfileViews::MODE_FULL,
                    'id' => $viewer->id,
                    'username' => $viewer->username,
                    'name' => trim(($viewer->first_name ?? '').' '.($viewer->last_name ?? '')),
                    'first_name' => $viewer->first_name,
                    'last_name' => $viewer->last_name,
                    'title' => $this->views->headlineOf($viewer),
                    'profile_image_url' => $viewer->profile_image_url,
                    'has_verified_badge' => (bool) $viewer->has_verified_badge,
                    'is_connected' => $connectedIds->has($viewer->id),
                    'viewed_at' => $viewedAt,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function anonymousEntry(object $entry, ?string $viewedAt): array
    {
        $semiPrivate = $entry->viewer_mode === ProfileViews::MODE_SEMI_PRIVATE;

        return [
            'key' => (string) $entry->entry_key,
            'is_anonymous' => true,
            'mode' => $semiPrivate ? ProfileViews::MODE_SEMI_PRIVATE : ProfileViews::MODE_PRIVATE,
            'name' => $semiPrivate ? 'Someone on Mind Unite' : 'Anonymous Mind Unite member',
            'title' => $semiPrivate ? $entry->viewer_headline : null,
            'viewed_at' => $viewedAt,
        ];
    }

    private function connectedIds(User $member): Collection
    {
        return Connection::query()
            ->accepted()
            ->forUser($member->id)
            ->get(['sender_id', 'receiver_id'])
            ->map(fn (Connection $connection): int => (int) ($connection->sender_id === $member->id
                ? $connection->receiver_id
                : $connection->sender_id))
            ->flip();
    }
}
