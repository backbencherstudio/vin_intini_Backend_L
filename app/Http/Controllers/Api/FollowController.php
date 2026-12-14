<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserFollow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class FollowController extends Controller
{
    public function followers(Request $request): JsonResponse
    {
        $currentUser = $request->user();
        $search = trim((string) $request->query('search', ''));
        $limit = max(1, min((int) ($request->input('limit') ?? $request->input('per_page') ?? 10), 100));

        $baseQuery = UserFollow::query()->where('following_id', $currentUser->id)
            ->whereHas('follower', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers());

        $totalFollowersCount = (clone $baseQuery)->count();

        if ($search !== '') {
            $baseQuery->whereHas('follower', function ($q) use ($search): void {
                $q->where(function ($sub) use ($search): void {
                    $sub->where('first_name', 'LIKE', "%{$search}%")
                        ->orWhere('last_name', 'LIKE', "%{$search}%")
                        ->orWhere('username', 'LIKE', "%{$search}%");
                });
            });
            $filteredFollowersCount = (clone $baseQuery)->count();
        } else {
            $filteredFollowersCount = $totalFollowersCount;
        }

        $paginated = $baseQuery->with('follower:id,username,first_name,last_name,title,profile_image')
            ->latest('id')
            ->cursorPaginate(perPage: $limit, cursor: $request->input('cursor'));

        $followingIds = UserFollow::query()
            ->where('follower_id', $currentUser->id)
            ->pluck('following_id')
            ->all();

        $mutualConnections = $this->buildMutualConnectionsMap(
            $currentUser->id,
            $paginated->getCollection()->pluck('follower_id')->values()
        );

        $formattedData = $paginated->getCollection()->map(function (UserFollow $follow) use ($followingIds, $mutualConnections): ?array {
            if (! $follow->follower) {
                return null;
            }

            $mutualConnectionData = $mutualConnections[$follow->follower_id] ?? [
                'count' => 0,
                'preview' => [],
            ];

            return [
                'id' => $follow->id,
                'user' => $this->formatUser($follow->follower),
                'is_following_back' => in_array($follow->follower_id, $followingIds, true),
                'mutual_connections_count' => $mutualConnectionData['count'],
                'mutual_connections' => $mutualConnectionData['preview'],
                'followed_at' => optional($follow->created_at)?->toDateTimeString(),
            ];
        })->filter()->values();

        $totalPages = $filteredFollowersCount > 0 ? (int) ceil($filteredFollowersCount / $limit) : 0;

        if ($paginated->isEmpty()) {
            return response()->json([
                'success' => true,
                'message' => $search !== '' ? 'No followers found for this search.' : 'You have no followers yet.',
                'status' => 'success',
                'total_followers' => $totalFollowersCount,
                'data' => [],
                'stats' => [
                    'total_followers' => $totalFollowersCount,
                    'filtered_followers' => $filteredFollowersCount,
                ],
                'total' => $filteredFollowersCount,
                'limit' => $limit,
                'current_page' => 1,
                'total_page' => $totalPages,
                'last_page' => $totalPages,
                'pagination' => $this->cursorPaginationMeta($paginated, $filteredFollowersCount),
                'filters' => [
                    'search' => $search !== '' ? $search : null,
                ],
            ], 200);
        }

        return response()->json([
            'success' => true,
            'message' => 'Followers retrieved successfully.',
            'status' => 'success',
            'total_followers' => $totalFollowersCount,
            'data' => $formattedData,
            'stats' => [
                'total_followers' => $totalFollowersCount,
                'filtered_followers' => $filteredFollowersCount,
            ],
            'total' => $filteredFollowersCount,
            'limit' => $paginated->perPage(),
            'current_page' => 1,
            'total_page' => $totalPages,
            'last_page' => $totalPages,
            'pagination' => $this->cursorPaginationMeta($paginated, $filteredFollowersCount),
            'filters' => [
                'search' => $search !== '' ? $search : null,
            ],
        ], 200);
    }

    public function following(Request $request): JsonResponse
    {
        $currentUser = $request->user();
        $search = trim((string) $request->query('search', ''));
        $limit = max(1, min((int) ($request->input('limit') ?? $request->input('per_page') ?? 10), 100));

        $baseQuery = UserFollow::query()->where('follower_id', $currentUser->id)
            ->whereHas('following', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers());

        $totalFollowingCount = (clone $baseQuery)->count();

        if ($search !== '') {
            $baseQuery->whereHas('following', function ($q) use ($search): void {
                $q->where(function ($sub) use ($search): void {
                    $sub->where('first_name', 'LIKE', "%{$search}%")
                        ->orWhere('last_name', 'LIKE', "%{$search}%")
                        ->orWhere('username', 'LIKE', "%{$search}%");
                });
            });
            $filteredFollowingCount = (clone $baseQuery)->count();
        } else {
            $filteredFollowingCount = $totalFollowingCount;
        }

        $paginated = $baseQuery->with('following:id,username,first_name,last_name,title,profile_image')
            ->latest('id')
            ->cursorPaginate(perPage: $limit, cursor: $request->input('cursor'));

        $followerIds = UserFollow::query()
            ->where('following_id', $currentUser->id)
            ->pluck('follower_id')
            ->all();

        $mutualConnections = $this->buildMutualConnectionsMap(
            $currentUser->id,
            $paginated->getCollection()->pluck('following_id')->values()
        );

        $formattedData = $paginated->getCollection()->map(function (UserFollow $follow) use ($followerIds, $mutualConnections): ?array {
            if (! $follow->following) {
                return null;
            }

            $mutualConnectionData = $mutualConnections[$follow->following_id] ?? [
                'count' => 0,
                'preview' => [],
            ];

            return [
                'id' => $follow->id,
                'user' => $this->formatUser($follow->following),
                'is_followed_back' => in_array($follow->following_id, $followerIds, true),
                'mutual_connections_count' => $mutualConnectionData['count'],
                'mutual_connections' => $mutualConnectionData['preview'],
                'followed_at' => optional($follow->created_at)?->toDateTimeString(),
            ];
        })->filter()->values();

        $totalPages = $filteredFollowingCount > 0 ? (int) ceil($filteredFollowingCount / $limit) : 0;

        if ($paginated->isEmpty()) {
            return response()->json([
                'success' => true,
                'message' => $search !== '' ? 'No following users found for this search.' : 'You are not following anyone yet.',
                'status' => 'success',
                'total_following' => $totalFollowingCount,
                'data' => [],
                'stats' => [
                    'total_following' => $totalFollowingCount,
                    'filtered_following' => $filteredFollowingCount,
                ],
                'total' => $filteredFollowingCount,
                'limit' => $limit,
                'current_page' => 1,
                'total_page' => $totalPages,
                'last_page' => $totalPages,
                'pagination' => $this->cursorPaginationMeta($paginated, $filteredFollowingCount),
                'filters' => [
                    'search' => $search !== '' ? $search : null,
                ],
            ], 200);
        }

        return response()->json([
            'success' => true,
            'message' => 'Following users retrieved successfully.',
            'status' => 'success',
            'total_following' => $totalFollowingCount,
            'data' => $formattedData,
            'stats' => [
                'total_following' => $totalFollowingCount,
                'filtered_following' => $filteredFollowingCount,
            ],
            'total' => $filteredFollowingCount,
            'limit' => $paginated->perPage(),
            'current_page' => 1,
            'total_page' => $totalPages,
            'last_page' => $totalPages,
            'pagination' => $this->cursorPaginationMeta($paginated, $filteredFollowingCount),
            'filters' => [
                'search' => $search !== '' ? $search : null,
            ],
        ], 200);
    }

    private function cursorPaginationMeta($paginated, int $total): array
    {
        return [
            'per_page' => $paginated->perPage(),
            'next_cursor' => $paginated->nextCursor()?->encode(),
            'prev_cursor' => $paginated->previousCursor()?->encode(),
            'has_more_pages' => $paginated->hasMorePages(),
            'total' => $total,
        ];
    }

    public function unfollow(Request $request, $identifier): JsonResponse
    {
        $currentUser = $request->user();

        $user = User::withTrashed()->byIdentifier($identifier)->firstOrFail();

        UserFollow::query()
            ->where('follower_id', $currentUser->id)
            ->where('following_id', $user->id)
            ->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Unfollowed successfully.',
            'data' => [
                'user' => $this->formatUser($user),
                'is_following' => false,
            ],
        ], 200);
    }

    public function follow(Request $request, $identifier): JsonResponse
    {
        $currentUser = $request->user();

        $user = User::byIdentifier($identifier)->first();

        if (! $user || $user->isShieldedFrom($currentUser)) {
            throw ValidationException::withMessages([
                'user_id' => ['User not found.'],
            ]);
        }

        if ($currentUser->id === $user->id) {
            throw ValidationException::withMessages([
                'user_id' => ['You cannot follow yourself.'],
            ]);
        }

        $follow = UserFollow::query()->firstOrCreate([
            'follower_id' => $currentUser->id,
            'following_id' => $user->id,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => $follow->wasRecentlyCreated
                ? 'Followed successfully.'
                : 'You are already following this user.',
            'data' => [
                'user' => $this->formatUser($user),
                'is_following' => true,
            ],
        ], $follow->wasRecentlyCreated ? 201 : 200);
    }

    private function formatUser(User $user): array
    {
        if (! $user) {
            return [];
        }

        return [
            'id' => $user->id,
            'username' => $user->username,
            'name' => trim(($user->first_name ?? '').' '.($user->last_name ?? '')),
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'title' => $user->title,
            'profile_image' => $user->profile_image,
            'profile_image_url' => $user->profile_image_url,
            'has_verified_badge' => (bool) $user?->has_verified_badge,
            'cover_image' => $user->cover_image,
            'cover_image_url' => $user->cover_image_url,
        ];
    }

    private function buildMutualConnectionsMap(int $currentUserId, Collection $counterpartIds): array
    {
        if ($counterpartIds->isEmpty()) {
            return [];
        }

        $currentFollowingIds = UserFollow::query()
            ->where('follower_id', $currentUserId)
            ->whereHas('following', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->pluck('following_id')
            ->unique()
            ->values();

        if ($currentFollowingIds->isEmpty()) {
            return [];
        }

        $mutualFollowRows = UserFollow::query()
            ->whereIn('follower_id', $counterpartIds->all())
            ->whereIn('following_id', $currentFollowingIds->all())
            ->whereHas('follower', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->whereHas('following', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->get(['follower_id', 'following_id']);

        $mutualUserIds = $mutualFollowRows
            ->pluck('following_id')
            ->unique()
            ->values();

        if ($mutualUserIds->isEmpty()) {
            return [];
        }

        $mutualUsers = User::query()
            ->whereIn('id', $mutualFollowRows->pluck('following_id')->unique())
            ->get(['id', 'username', 'first_name', 'last_name', 'title', 'profile_image'])
            ->keyBy('id');

        $mutualConnections = [];

        foreach ($counterpartIds as $counterpartId) {
            $counterpartMutualIds = $mutualFollowRows
                ->where('follower_id', $counterpartId)
                ->pluck('following_id')
                ->unique()
                ->values();

            $preview = $counterpartMutualIds
                ->map(fn (int $userId) => $mutualUsers->get($userId))
                ->filter()
                ->map(fn (User $user): array => $this->formatUser($user))
                ->take(1)
                ->values();

            $mutualConnections[$counterpartId] = [
                'count' => $counterpartMutualIds->count(),
                'preview' => $preview,
            ];
        }

        return $mutualConnections;
    }
}
