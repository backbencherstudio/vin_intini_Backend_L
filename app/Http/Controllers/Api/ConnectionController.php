<?php

namespace App\Http\Controllers\Api;

use App\Events\ConnectionRemoved;
use App\Http\Controllers\Controller;
use App\Models\Connection;
use App\Models\Conversation;
use App\Models\User;
use App\Models\UserFollow;
use App\Notifications\ConnectionRequestAcceptedNotification;
use App\Notifications\ConnectionRequestEmailNotification;
use App\Notifications\ConnectionRequestReceivedNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ConnectionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $currentUser = $request->user();
        $search = trim((string) $request->query('search', ''));
        $sort = strtolower(trim((string) $request->query('sort', 'recent')));
        $perPage = max(1, min($request->integer('limit', $request->integer('per_page', 10)), 100));
        [$offset, $page, $cursor] = $this->resolveOffsetCursor($request, $perPage);

        $connections = Connection::query()
            ->accepted()
            ->forUser($currentUser->id)
            ->whereHas('sender', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->whereHas('receiver', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->with([
                'sender:id,username,first_name,last_name,title,profile_image',
                'sender.profile:user_id,profession',
                'receiver:id,username,first_name,last_name,title,profile_image',
                'receiver.profile:user_id,profession',
            ])
            ->orderByDesc('responded_at')
            ->orderByDesc('id')
            ->get();

        if ($connections->isEmpty()) {
            return response()->json([
                'success' => true,
                'message' => 'No accepted connection found.',
                'status' => 'success',
                'data' => [],
                'stats' => [
                    'total_connections' => 0,
                    'filtered_connections' => 0,
                ],
                'total' => 0,
                'limit' => $perPage,
                'current_page' => $page,
                'total_page' => 0,
                'last_page' => 0,
                'pagination' => [
                    'per_page' => $perPage,
                    'next_cursor' => null,
                    'prev_cursor' => null,
                    'has_more_pages' => false,
                    'total' => 0,
                ],
                'filters' => [
                    'search' => $search !== '' ? $search : null,
                    'sort' => $sort,
                ],
            ], 200);
        }

        $counterpartIds = $connections
            ->map(fn (Connection $connectionRequest) => $connectionRequest->sender_id === $currentUser->id
                ? $connectionRequest->receiver_id
                : $connectionRequest->sender_id)
            ->unique()
            ->values();

        $followingIds = UserFollow::query()
            ->where('follower_id', $currentUser->id)
            ->whereIn('following_id', $counterpartIds)
            ->pluck('following_id')
            ->toArray();

        $items = $connections->map(function (Connection $connectionRequest) use ($currentUser): array {
            $counterpart = $connectionRequest->sender_id === $currentUser->id
                ? $connectionRequest->receiver
                : $connectionRequest->sender;

            return [
                'payload' => $this->formatConnectionRequest($connectionRequest, $currentUser->id, []),
                'search_name' => trim(($counterpart->first_name ?? '').' '.($counterpart->last_name ?? '')),
                'connected_at' => $connectionRequest->responded_at?->timestamp ?? $connectionRequest->created_at?->timestamp ?? 0,
            ];
        });

        if ($search !== '') {
            $normalizedSearch = mb_strtolower($search);

            $items = $items->filter(fn (array $item): bool => str_contains(mb_strtolower($item['search_name']), $normalizedSearch));
        }

        $items = (match ($sort) {
            'old', 'oldest' => $items->sortBy('connected_at'),
            'az', 'a-z', 'name' => $items->sortBy('search_name', SORT_NATURAL | SORT_FLAG_CASE),
            'za', 'z-a' => $items->sortByDesc('search_name', SORT_NATURAL | SORT_FLAG_CASE),
            default => $items->sortByDesc('connected_at'),
        })->values();

        $filteredTotal = $items->count();
        $paginatedItems = $items
            ->slice($offset, $perPage)
            ->values();

        $paginationMeta = $this->buildOffsetCursorMeta($offset, $paginatedItems->count(), $perPage, $filteredTotal);

        $totalPages = $filteredTotal > 0 ? (int) ceil($filteredTotal / $perPage) : 0;
        $currentPage = $cursor ? ((int) floor($offset / $perPage) + 1) : $page;

        $pageCounterpartIds = $paginatedItems
            ->map(fn (array $item) => $item['payload']['user']['id'] ?? null)
            ->filter()
            ->unique()
            ->values();

        $mutualConnections = $this->buildMutualConnectionsMap($currentUser->id, $pageCounterpartIds);

        $premiumUserIds = $this->loadPremiumUserIds($pageCounterpartIds);

        $connectionData = $paginatedItems->map(function (array $item) use ($mutualConnections, $followingIds, $premiumUserIds) {
            $connection = $item['payload'];

            if (! $connection['user']) {
                return null;
            }

            $counterpartId = $connection['user']['id'];

            $connection['mutual_connections_count'] = $mutualConnections[$counterpartId]['count'] ?? 0;
            $connection['mutual_connections'] = $mutualConnections[$counterpartId]['preview'] ?? [];

            $connection['user']['is_following'] = in_array($counterpartId, $followingIds);
            $connection['user']['has_premium'] = in_array($counterpartId, $premiumUserIds);

            return $connection;
        })->filter()->values();

        return response()->json([
            'success' => true,
            'message' => 'Connections retrieved successfully.',
            'status' => 'success',
            'data' => $connectionData,
            'stats' => [
                'total_connections' => $connections->count(),
                'filtered_connections' => $filteredTotal,
            ],
            'total' => $filteredTotal,
            'limit' => $perPage,
            'current_page' => $currentPage,
            'total_page' => $totalPages,
            'last_page' => $totalPages,
            'pagination' => $paginationMeta,
            'filters' => [
                'search' => $search !== '' ? $search : null,
                'sort' => $sort,
            ],
        ], 200);
    }

    public function requests(Request $request): JsonResponse
    {
        $currentUser = $request->user();
        $search = trim((string) $request->query('search', ''));

        $perPage = max(1, min($request->integer('limit', $request->integer('per_page', 10)), 100));
        [$offset, $page, $cursor] = $this->resolveOffsetCursor($request, $perPage);

        $requests = Connection::query()
            ->pending()
            ->where('receiver_id', $currentUser->id)
            ->whereHas('sender', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->whereHas('receiver', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->with([
                'sender:id,username,first_name,last_name,title,profile_image',
                'sender.profile:user_id,profession',
                'receiver:id,username,first_name,last_name,title,profile_image',
                'receiver.profile:user_id,profession',
            ])
            ->orderByDesc('responded_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        if ($requests->isEmpty()) {
            return response()->json([
                'success' => true,
                'message' => 'No pending connection requests found.',
                'status' => 'success',
                'data' => [],
                'stats' => [
                    'total_requests' => 0,
                    'filtered_requests' => 0,
                ],
                'total' => 0,
                'limit' => $perPage,
                'current_page' => $page,
                'total_page' => 0,
                'last_page' => 0,
                'pagination' => $this->buildOffsetCursorMeta(0, 0, $perPage, 0),
                'filters' => [
                    'search' => $search !== '' ? $search : null,
                ],
            ], 200);
        }

        $items = $requests->map(function (Connection $connectionRequest) use ($currentUser): array {
            $counterpart = $connectionRequest->sender_id === $currentUser->id
                ? $connectionRequest->receiver
                : $connectionRequest->sender;

            return [
                'request' => $connectionRequest,
                'search_name' => trim(($counterpart->first_name ?? '').' '.($counterpart->last_name ?? '')),
                'search_title' => (string) ($counterpart->title ?? ''),
                'username' => $counterpart->username ?? '',
            ];
        });

        if ($search !== '') {
            $normalizedSearch = mb_strtolower($search);
            $items = $items->filter(fn (array $item): bool => str_contains(mb_strtolower($item['search_name']), $normalizedSearch)
                || str_contains(mb_strtolower($item['search_title']), $normalizedSearch)
                || str_contains(mb_strtolower($item['username']), $normalizedSearch));
        }

        $totalFiltered = $items->count();
        $paginatedItems = $items->slice($offset, $perPage)->values();

        $currentPageRequests = $paginatedItems->pluck('request')->values();

        $counterpartIds = $currentPageRequests->map(fn (Connection $connectionRequest) => $connectionRequest->sender_id === $currentUser->id
            ? $connectionRequest->receiver_id
            : $connectionRequest->sender_id)->unique()->values();

        $mutualConnections = $this->buildMutualConnectionsMap($currentUser->id, $counterpartIds);

        $lastPage = (int) ceil($totalFiltered / $perPage);
        $currentPage = $cursor ? ((int) floor($offset / $perPage) + 1) : $page;
        $paginationMeta = $this->buildOffsetCursorMeta($offset, $currentPageRequests->count(), $perPage, $totalFiltered);

        if ($currentPageRequests->isEmpty()) {
            return response()->json([
                'success' => true,
                'message' => $search !== '' ? 'No pending connection requests found for this search.' : 'No pending connection requests found.',
                'status' => 'success',
                'data' => [],
                'stats' => [
                    'total_requests' => $requests->count(),
                    'filtered_requests' => $totalFiltered,
                ],
                'total' => $totalFiltered,
                'limit' => $perPage,
                'current_page' => $currentPage,
                'total_page' => $lastPage,
                'last_page' => $lastPage,
                'pagination' => $paginationMeta,
                'filters' => [
                    'search' => $search !== '' ? $search : null,
                ],
            ], 200);
        }

        return response()->json([
            'success' => true,
            'message' => 'Connection requests retrieved successfully.',
            'status' => 'success',
            'data' => $currentPageRequests
                ->map(fn (Connection $connectionRequest): array => $this->formatConnectionRequest($connectionRequest, $currentUser->id, $mutualConnections, true))
                ->values(),
            'stats' => [
                'total_requests' => $requests->count(),
                'filtered_requests' => $totalFiltered,
            ],
            'total' => $totalFiltered,
            'limit' => $perPage,
            'current_page' => $currentPage,
            'total_page' => $lastPage,
            'last_page' => $lastPage,
            'pagination' => $paginationMeta,
            'filters' => [
                'search' => $search !== '' ? $search : null,
            ],
        ], 200);
    }

    public function suggestions(Request $request): JsonResponse
    {
        $currentUser = $request->user();
        $search = trim((string) $request->query('search', ''));
        $perPage = max(1, min((int) ($request->input('per_page') ?? $request->input('limit') ?? 12), 50));

        $excludedUserIds = Connection::query()
            ->where(function ($query) use ($currentUser): void {
                $query->where('sender_id', $currentUser->id)
                    ->orWhere('receiver_id', $currentUser->id);
            })
            ->whereIn('status', [Connection::STATUS_ACCEPTED, Connection::STATUS_PENDING])
            ->get(['sender_id', 'receiver_id'])
            ->toBase()
            ->map(fn ($conn) => $conn->sender_id === $currentUser->id ? $conn->receiver_id : $conn->sender_id)
            ->unique()
            ->values();

        $suggestionsQuery = User::query()
            ->excludeAdmins()
            ->select(['users.id', 'users.username', 'users.first_name', 'users.last_name', 'users.title', 'users.profile_image', 'users.cover_image'])
            ->with('profile:user_id,profession')
            ->join('user_profiles', 'users.id', '=', 'user_profiles.user_id')
            ->where('user_profiles.privacy_profile_visibility', 'everyone')
            ->where('users.id', '!=', $currentUser->id)
            ->whereNull('users.deleted_at')
            ->where('users.is_suspended', false)
            ->when($excludedUserIds->isNotEmpty(), function ($query) use ($excludedUserIds): void {
                $query->whereNotIn('users.id', $excludedUserIds->all());
            })
            ->when($search !== '', function ($query) use ($search): void {
                $searchTerms = preg_split('/\s+/', $search, -1, PREG_SPLIT_NO_EMPTY);

                $query->where(function ($q) use ($searchTerms): void {
                    foreach ($searchTerms as $term) {
                        $q->where(function ($subQuery) use ($term): void {
                            $subQuery
                                ->where('users.first_name', 'like', $term.'%')
                                ->orWhere('users.last_name', 'like', $term.'%')
                                ->orWhere('users.username', 'like', '%'.$term.'%')
                                ->orWhere('users.title', 'like', '%'.$term.'%')
                                ->orWhereRaw(
                                    "CONCAT_WS(' ', users.first_name, users.last_name) LIKE ?",
                                    ['%'.$term.'%']
                                );
                        });
                    }
                });
            })
            ->latest('users.id');

        $totalSuggestions = (clone $suggestionsQuery)->count();
        $paginator = $suggestionsQuery->cursorPaginate(perPage: $perPage, cursor: $request->input('cursor'));
        $totalPages = $totalSuggestions > 0 ? (int) ceil($totalSuggestions / $perPage) : 0;

        $candidateIds = $paginator->getCollection()->pluck('id')->values();

        $mutualConnections = $this->buildMutualConnectionsMap($currentUser->id, $candidateIds);

        $data = $paginator->getCollection()->map(function (User $candidate) use ($mutualConnections): array {
            $mutualConnectionData = $mutualConnections[$candidate->id] ?? ['count' => 0, 'preview' => []];

            return [
                'user' => $this->formatUser($candidate),
                'state' => 'not_connected',
                'action_label' => 'Connect',
                'pending_request_id' => null,
                'is_connectable' => true,
                'mutual_connections_count' => $mutualConnectionData['count'],
                'mutual_connections' => $mutualConnectionData['preview'],
            ];
        })->values();

        return response()->json([
            'success' => true,
            'message' => 'Connection suggestions retrieved successfully.',
            'status' => 'success',
            'data' => $data,
            'stats' => [
                'total_suggestions' => $totalSuggestions,
            ],
            'total' => $totalSuggestions,
            'limit' => $paginator->perPage(),
            'current_page' => 1,
            'total_page' => $totalPages,
            'last_page' => $totalPages,
            'pagination' => $this->buildEloquentCursorMeta($paginator, $totalSuggestions),
            'filters' => [
                'search' => $search !== '' ? $search : null,
            ],
        ], 200);
    }

    public function sentPendingRequests(Request $request): JsonResponse
    {
        $currentUser = $request->user();
        $search = trim((string) $request->query('search', ''));
        $perPage = max(1, min($request->integer('limit', $request->integer('per_page', 10)), 100));

        $pendingQuery = Connection::query()
            ->pending()
            ->where('sender_id', $currentUser->id)
            ->whereHas('receiver', function ($query) use ($search): void {
                $query->whereHas('profile');
                $query->whereNull('deleted_at')->visibleToMembers();
                if ($search !== '') {
                    $query->where(function ($q) use ($search): void {
                        $q->where('first_name', 'like', '%'.$search.'%')
                            ->orWhere('last_name', 'like', '%'.$search.'%')
                            ->orWhere('title', 'like', '%'.$search.'%');
                    });
                }
            })
            ->with(['receiver.profile:user_id,profession'])
            ->latest('id');

        $totalPending = (clone $pendingQuery)->count();
        $paginator = $pendingQuery->cursorPaginate(perPage: $perPage, cursor: $request->input('cursor'));
        $totalPages = $totalPending > 0 ? (int) ceil($totalPending / $perPage) : 0;

        $candidateIds = $paginator->getCollection()->pluck('receiver_id')->values();
        $mutualConnections = $this->buildMutualConnectionsMap($currentUser->id, $candidateIds);

        $data = $paginator->getCollection()->map(function (Connection $connection) use ($mutualConnections): array {
            $candidate = $connection->receiver;
            $mutualConnectionData = $mutualConnections[$candidate->id] ?? ['count' => 0, 'preview' => []];

            return [
                'id' => $connection->id,
                'status' => $connection->status,
                'user' => $this->formatUser($candidate),
                'state' => 'pending_sent',
                'action_label' => 'Pending',
                'pending_request_id' => $connection->id,
                'is_connectable' => false,
                'sent_since' => $connection->created_at?->format('d M, Y'),
                'requested_at' => $connection->created_at?->toDateTimeString(),
                'mutual_connections_count' => $mutualConnectionData['count'],
                'mutual_connections' => $mutualConnectionData['preview'],
            ];
        })->values();

        return response()->json([
            'success' => true,
            'message' => 'Sent pending requests retrieved successfully.',
            'status' => 'success',
            'data' => $data,
            'stats' => [
                'total_pending' => $totalPending,
            ],
            'total' => $totalPending,
            'limit' => $paginator->perPage(),
            'current_page' => 1,
            'total_page' => $totalPages,
            'last_page' => $totalPages,
            'pagination' => $this->buildEloquentCursorMeta($paginator, $totalPending),
            'filters' => [
                'search' => $search !== '' ? $search : null,
            ],
        ], 200);
    }

    private function resolveOffsetCursor(Request $request, int $perPage): array
    {
        $cursor = null;
        if ($request->filled('cursor')) {
            try {
                $cursor = Cursor::fromEncoded((string) $request->input('cursor'));
            } catch (\Throwable) {
                $cursor = null;
            }
        }

        $page = max(1, (int) $request->integer('page', 1));
        $offset = $cursor
            ? max(0, (int) ($cursor->parameter('offset') ?? 0))
            : (($page - 1) * $perPage);

        return [$offset, $page, $cursor];
    }

    private function buildOffsetCursorMeta(int $offset, int $returnedCount, int $perPage, int $total): array
    {
        $hasMorePages = ($offset + $returnedCount) < $total;

        return [
            'per_page' => $perPage,
            'next_cursor' => $hasMorePages ? (new Cursor(['offset' => $offset + $returnedCount]))->encode() : null,
            'prev_cursor' => $offset > 0 ? (new Cursor(['offset' => max(0, $offset - $perPage)]))->encode() : null,
            'has_more_pages' => $hasMorePages,
            'total' => $total,
        ];
    }

    private function buildEloquentCursorMeta($paginator, int $total): array
    {
        return [
            'per_page' => $paginator->perPage(),
            'next_cursor' => $paginator->nextCursor()?->encode(),
            'prev_cursor' => $paginator->previousCursor()?->encode(),
            'has_more_pages' => $paginator->hasMorePages(),
            'total' => $total,
        ];
    }

    public function sendRequest(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        $currentUser = $request->user();

        if ((int) $validated['user_id'] === $currentUser->id) {
            throw ValidationException::withMessages([
                'user_id' => ['You cannot send a connection request to yourself.'],
            ]);
        }

        $targetUser = User::query()->findOrFail($validated['user_id']);

        if ($targetUser->isShieldedFrom($currentUser)) {
            throw ValidationException::withMessages([
                'user_id' => ['Unable to send connection request to this user.'],
            ]);
        }

        $result = DB::transaction(function () use ($currentUser, $targetUser): array {
            $alreadyConnected = Connection::query()
                ->accepted()
                ->where(function ($query) use ($currentUser, $targetUser): void {
                    $query->where('sender_id', $currentUser->id)
                        ->where('receiver_id', $targetUser->id)
                        ->orWhere(function ($query) use ($currentUser, $targetUser): void {
                            $query->where('sender_id', $targetUser->id)
                                ->where('receiver_id', $currentUser->id);
                        });
                })
                ->first();

            if ($alreadyConnected) {
                return [
                    'status' => 'error',
                    'code' => 409,
                    'message' => 'You are already connected with this user.',
                    'connection' => $alreadyConnected,
                ];
            }

            $reversePendingRequest = Connection::query()
                ->pending()
                ->where('sender_id', $targetUser->id)
                ->where('receiver_id', $currentUser->id)
                ->first();

            if ($reversePendingRequest) {
                $reversePendingRequest->update([
                    'status' => Connection::STATUS_ACCEPTED,
                    'responded_at' => now(),
                ]);

                $this->ensureMutualFollows($currentUser, $targetUser);
                Conversation::betweenUsers($currentUser->id, $targetUser->id);

                return [
                    'status' => 'success',
                    'code' => 200,
                    'message' => 'Connection request accepted successfully.',
                    'connection' => $reversePendingRequest->fresh(),
                ];
            }

            $connectionRequest = Connection::query()->updateOrCreate(
                [
                    'sender_id' => $currentUser->id,
                    'receiver_id' => $targetUser->id,
                ],
                [
                    'status' => Connection::STATUS_PENDING,
                    'responded_at' => null,
                ]
            );

            return [
                'status' => 'success',
                'code' => 201,
                'message' => 'Connection request sent successfully.',
                'connection' => $connectionRequest->fresh(),
            ];
        });

        if ($result['status'] === 'error') {
            return response()->json([
                'status' => 'error',
                'message' => $result['message'],
            ], $result['code']);
        }

        if ((int) $result['code'] === 200 && $result['connection']->sender_id === $targetUser->id) {
            // Mutual/reverse pending request was auto-accepted; notify original requester in real time.
            $targetUser->notify(new ConnectionRequestAcceptedNotification($result['connection'], $currentUser));
        }

        if ((int) $result['code'] === 201 && $result['connection']->receiver_id === $targetUser->id) {
            // Notify the target user about the new connection request
            $targetUser->notify(new ConnectionRequestReceivedNotification($result['connection'], $currentUser));

            // Optionally, send an email notification for the connection request
            $targetUser->notify(new ConnectionRequestEmailNotification($currentUser, $targetUser, $result['connection']));
        }

        return response()->json([
            'status' => 'success',
            'message' => $result['message'],
            'data' => $this->formatConnectionRequest($result['connection']->loadMissing(['sender', 'receiver']), $currentUser->id, []),
        ], $result['code']);
    }

    public function accept(Request $request, Connection $connectionRequest): JsonResponse
    {
        $currentUser = $request->user();

        if (! $this->receiverCanManage($connectionRequest, $currentUser->id)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only the request receiver can accept this connection request.',
            ], 403);
        }

        if (! $connectionRequest->sender) {
            return response()->json([
                'status' => 'error',
                'message' => 'The sender of this request no longer has an active account.',
            ], 404);
        }

        if ($connectionRequest->status === Connection::STATUS_ACCEPTED) {
            return response()->json([
                'status' => 'success',
                'message' => 'Connection request already accepted.',
                'data' => $this->formatConnectionRequest($connectionRequest->loadMissing(['sender', 'receiver']), $currentUser->id, []),
            ], 200);
        }

        if ($connectionRequest->status !== Connection::STATUS_PENDING) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only pending connection requests can be accepted.',
            ], 422);
        }

        $acceptedConnectionRequest = DB::transaction(function () use ($connectionRequest) {
            $connectionRequest->update([
                'status' => Connection::STATUS_ACCEPTED,
                'responded_at' => now(),
            ]);

            $this->ensureMutualFollows($connectionRequest->sender, $connectionRequest->receiver);
            Conversation::betweenUsers($connectionRequest->sender_id, $connectionRequest->receiver_id);

            return $connectionRequest->fresh()->loadMissing(['sender', 'receiver']);
        });

        $acceptedConnectionRequest->sender->notify(new ConnectionRequestAcceptedNotification($acceptedConnectionRequest, $currentUser));

        return response()->json([
            'status' => 'success',
            'message' => 'Connection request accepted successfully.',
            'data' => $this->formatConnectionRequest($acceptedConnectionRequest, $currentUser->id, []),
        ], 200);
    }

    public function ignore(Request $request, Connection $connectionRequest): JsonResponse
    {
        $currentUser = $request->user();

        if (! $this->receiverCanManage($connectionRequest, $currentUser->id)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only the request receiver can ignore this connection request.',
            ], 403);
        }

        if ($connectionRequest->status !== Connection::STATUS_PENDING) {
            return response()->json([
                'status' => 'error',
                'message' => 'Only pending connection requests can be ignored.',
            ], 422);
        }

        $connectionRequest->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'Connection request ignored successfully.',
            'data' => [
                'message' => 'The user can now send you a new connection request if they wish.',
            ],
        ], 200);
    }

    public function removeConnection(Request $request, $identifier): JsonResponse
    {
        $currentUser = $request->user();

        if (empty($identifier) || $identifier === 'undefined' || $identifier === 'null') {
            return response()->json([
                'status' => 'error',
                'message' => 'Invalid connection or user identifier provided.',
            ], 422);
        }

        // 1. Check if $identifier is a numeric Connection record ID involving currentUser
        $rawIdentifier = trim((string) $identifier);
        $connection = ctype_digit($rawIdentifier)
            ? Connection::query()
                ->where('id', (int) $rawIdentifier)
                ->where(function ($query) use ($currentUser): void {
                    $query->where('sender_id', $currentUser->id)
                        ->orWhere('receiver_id', $currentUser->id);
                })
                ->first()
            : null;

        if ($connection) {
            $targetUserId = $connection->sender_id === $currentUser->id
                ? $connection->receiver_id
                : $connection->sender_id;
            $user = User::withTrashed()->find($targetUserId);
        } else {
            // 2. Otherwise look up User safely by username or numeric ID
            $user = User::withTrashed()
                ->byIdentifier($rawIdentifier)
                ->first();
        }

        if (! $user) {
            return response()->json([
                'status' => 'error',
                'message' => 'Connection or user not found.',
            ], 404);
        }

        if ($currentUser->id === $user->id) {
            throw ValidationException::withMessages([
                'user_id' => ['You cannot remove connection with yourself.'],
            ]);
        }

        DB::transaction(function () use ($currentUser, $user): void {
            Connection::query()
                ->where(function ($query) use ($currentUser, $user): void {
                    $query->where('sender_id', $currentUser->id)
                        ->where('receiver_id', $user->id)
                        ->orWhere(function ($query) use ($currentUser, $user): void {
                            $query->where('sender_id', $user->id)
                                ->where('receiver_id', $currentUser->id);
                        });
                })
                ->delete();

            UserFollow::query()
                ->where(function ($query) use ($currentUser, $user): void {
                    $query->where('follower_id', $currentUser->id)
                        ->where('following_id', $user->id)
                        ->orWhere(function ($query) use ($currentUser, $user): void {
                            $query->where('follower_id', $user->id)
                                ->where('following_id', $currentUser->id);
                        });
                })
                ->delete();

            $conversation = Conversation::query()
                ->where(function ($query) use ($currentUser, $user): void {
                    $query->where('user_id_1', $currentUser->id)
                        ->where('user_id_2', $user->id)
                        ->orWhere(function ($query) use ($currentUser, $user): void {
                            $query->where('user_id_1', $user->id)
                                ->where('user_id_2', $currentUser->id);
                        });
                })
                ->first();

            if ($conversation) {
                event(new ConnectionRemoved($conversation, $user, $currentUser->id));
            }
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Connection removed successfully.',
            'data' => [
                'user' => $this->formatUser($user),
                'is_connected' => false,
                'is_following' => false,
            ],
        ], 200);
    }

    private function receiverCanManage(Connection $connectionRequest, int $userId): bool
    {
        return $connectionRequest->receiver_id === $userId;
    }

    private function ensureMutualFollows(User $firstUser, User $secondUser): void
    {
        UserFollow::query()->firstOrCreate([
            'follower_id' => $firstUser->id,
            'following_id' => $secondUser->id,
        ]);

        UserFollow::query()->firstOrCreate([
            'follower_id' => $secondUser->id,
            'following_id' => $firstUser->id,
        ]);
    }

    private function loadPremiumUserIds(Collection $userIds): array
    {
        return User::verifiedBadgeUserIds($userIds);
    }

    private function buildMutualConnectionsMap(int $currentUserId, Collection $counterpartIds): array
    {
        if ($counterpartIds->isEmpty()) {
            return [];
        }

        $currentConnections = Connection::query()
            ->accepted()
            ->where(function ($query) use ($currentUserId): void {
                $query->where('sender_id', $currentUserId)
                    ->orWhere('receiver_id', $currentUserId);
            })
            ->whereHas('sender', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->whereHas('receiver', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->get(['sender_id', 'receiver_id'])
            ->map(fn (Connection $connectionRequest) => $connectionRequest->sender_id === $currentUserId
                ? $connectionRequest->receiver_id
                : $connectionRequest->sender_id)
            ->unique()
            ->values();

        if ($currentConnections->isEmpty()) {
            return [];
        }

        $relatedConnections = Connection::query()
            ->accepted()
            ->where(function ($query) use ($currentConnections, $counterpartIds): void {
                $query->where(function ($q) use ($currentConnections, $counterpartIds): void {
                    $q->whereIn('sender_id', $currentConnections->all())
                        ->whereIn('receiver_id', $counterpartIds->all());
                })->orWhere(function ($q) use ($currentConnections, $counterpartIds): void {
                    $q->whereIn('sender_id', $counterpartIds->all())
                        ->whereIn('receiver_id', $currentConnections->all());
                });
            })
            ->whereHas('sender', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->whereHas('receiver', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->get(['sender_id', 'receiver_id']);

        $currentSet = array_flip($currentConnections->all());
        $adjacency = [];

        foreach ($relatedConnections as $connectionRequest) {
            if (isset($currentSet[$connectionRequest->sender_id])) {
                $adjacency[$connectionRequest->receiver_id][] = $connectionRequest->sender_id;
            }
            if (isset($currentSet[$connectionRequest->receiver_id])) {
                $adjacency[$connectionRequest->sender_id][] = $connectionRequest->receiver_id;
            }
        }

        $map = [];
        $mutualUserIds = collect();

        foreach ($counterpartIds as $counterpartId) {
            $mutualIds = collect($adjacency[$counterpartId] ?? [])
                ->intersect($currentConnections)
                ->reject(fn (int $userId): bool => $userId === $currentUserId || $userId === $counterpartId)
                ->unique()
                ->values();

            $map[$counterpartId] = $mutualIds;
            $mutualUserIds = $mutualUserIds->merge($mutualIds);
        }

        $mutualUsers = User::query()
            ->whereIn('id', $mutualUserIds->unique()->values())
            ->get(['id', 'username', 'first_name', 'last_name', 'title', 'profile_image'])
            ->keyBy('id');

        $formatted = [];
        foreach ($map as $counterpartId => $mutualIds) {
            $validMutualIds = $mutualIds->filter(fn ($id) => $mutualUsers->has($id));

            $formatted[$counterpartId] = [
                'count' => $validMutualIds->count(),
                'preview' => $validMutualIds->take(1)
                    ->map(fn ($id): array => $this->formatUser($mutualUsers->get($id)))
                    ->values()
                    ->toArray(),
            ];
        }

        return $formatted;
    }

    private function formatConnectionRequest(Connection $connectionRequest, int $currentUserId, array $mutualConnections, bool $includeHistoryDetails = false): array
    {
        $counterpart = $connectionRequest->sender_id === $currentUserId
            ? $connectionRequest->receiver
            : $connectionRequest->sender;

        if (! $counterpart) {
            return ['id' => $connectionRequest->id, 'user' => null, 'status' => 'deleted'];
        }

        $counterpartData = $this->formatUser($counterpart);
        $mutualConnectionData = $mutualConnections[$counterpart->id] ?? ['count' => 0, 'preview' => []];

        $payload = [
            'id' => $connectionRequest->id,
            'status' => $connectionRequest->status,
            'status_label' => ucfirst($connectionRequest->status),
            'is_incoming' => $connectionRequest->receiver_id === $currentUserId,
            'is_outgoing' => $connectionRequest->sender_id === $currentUserId,
            'can_accept' => false,
            'can_ignore' => false,
            'connected_since' => $connectionRequest->status === Connection::STATUS_ACCEPTED && $connectionRequest->responded_at
                ? $connectionRequest->responded_at->format('d M, Y')
                : null,
            'sent_since' => $connectionRequest->status === Connection::STATUS_PENDING && $connectionRequest->created_at
                ? $connectionRequest->created_at->format('d M, Y')
                : null,
            'user' => $counterpartData,
            'mutual_connections_count' => $mutualConnectionData['count'],
            'mutual_connections' => $mutualConnectionData['preview'],
        ];

        if ($includeHistoryDetails) {
            $payload['message'] = $this->requestMessage($connectionRequest, $currentUserId, $counterpartData['name']);
            $payload['direction'] = $connectionRequest->receiver_id === $currentUserId ? 'incoming' : 'outgoing';
            $payload['requested_at'] = $connectionRequest->created_at?->toDateTimeString();
            $payload['responded_at'] = $connectionRequest->responded_at?->toDateTimeString();
            $payload['can_accept'] = $connectionRequest->status === Connection::STATUS_PENDING && $connectionRequest->receiver_id === $currentUserId;
            $payload['can_ignore'] = $connectionRequest->status === Connection::STATUS_PENDING && $connectionRequest->receiver_id === $currentUserId;
        }

        return $payload;
    }

    private function requestMessage(Connection $connectionRequest, int $currentUserId, string $counterpartName): string
    {
        if ($connectionRequest->status === Connection::STATUS_ACCEPTED) {
            return 'You both are now connected';
        }

        if ($connectionRequest->status === Connection::STATUS_IGNORED) {
            return $connectionRequest->receiver_id === $currentUserId
                ? 'You ignored '.$counterpartName.'\'s invitation'
                : $counterpartName.' ignored your invitation';
        }

        return $connectionRequest->sender_id === $currentUserId
            ? 'Connection request sent'
            : $counterpartName.' sent you a connection request';
    }

    private function formatUser(User $user): array
    {
        if (! $user) {
            return [];
        }

        $title = $user->title;
        if (! filled($title) && $user->relationLoaded('profile')) {
            $profession = $user->profile?->profession;
            if (is_array($profession)) {
                $title = implode(' | ', array_filter(array_map('strval', $profession))) ?: null;
            } elseif (filled($profession)) {
                $title = (string) $profession;
            }
        }

        return [
            'id' => $user->id,
            'username' => $user->username,
            'name' => trim(($user->first_name ?? '').' '.($user->last_name ?? '')),
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'title' => $title,
            'profile_image' => $user->profile_image,
            'profile_image_url' => $user->profile_image_url,
            'has_verified_badge' => (bool) $user?->has_verified_badge,
            'cover_image' => $user->cover_image,
            'cover_image_url' => $user->cover_image_url,
        ];
    }
}
