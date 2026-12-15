<?php

namespace App\Http\Controllers\Api;

use App\Events\IndustryConversationRead;
use App\Events\IndustryConversationUpdated;
use App\Http\Controllers\Controller;
use App\Models\Industry;
use App\Models\IndustryConversation;
use App\Models\IndustryMessage;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Messaging\MessageSupportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class IndustryConversationController extends Controller
{
    public function __construct(
        protected MessageSupportService $support
    ) {}

    /**
     * List conversations for the industry dashboard or for a user chatting with industries.
     */
    public function index(Request $request): JsonResponse
    {
        $currentUser = $request->user();
        $status = trim((string) $request->query('status', ''));
        $search = trim((string) $request->query('search', ''));
        $mode = $request->query('mode', 'industry'); // 'industry' or 'user'

        $isIndustryMode = $mode !== 'user' && $currentUser->industry()->exists();

        if ($isIndustryMode) {
            $industry = $currentUser->industry;

            $conversations = IndustryConversation::forIndustry($industry->id)
                ->notDeletedForIndustry()
                ->when(
                    $status === 'archived',
                    fn ($q) => $q->archivedOnlyForIndustry(),
                    fn ($q) => $q->notArchivedForIndustry()
                )
                ->with(['lastMessage', 'user' => fn ($q) => $q->withTrashed()])
                ->orderByDesc('updated_at')
                ->get();

            $premiumUserIds = User::verifiedBadgeUserIds($conversations->pluck('user_id'));

            $unreadCounts = IndustryConversation::unreadCountsForIndustry($industry->id, $status === 'archived');
            $blockedUserIds = UserBlock::blockedUserIdsFor($currentUser->id);

            $data = $conversations
                ->map(function (IndustryConversation $conv) use ($premiumUserIds, $unreadCounts, $blockedUserIds): ?array {
                    $otherUser = $conv->user;
                    if (! $otherUser) {
                        return null;
                    }

                    $lastMsg = $conv->lastMessage;
                    $clearedId = $conv->industry_cleared_message_id;
                    $visibleLast = ($lastMsg && (! $clearedId || $lastMsg->id > $clearedId)) ? $lastMsg : null;

                    $userName = trim(($otherUser->first_name ?? '').' '.($otherUser->last_name ?? ''));

                    return [
                        'id' => $conv->id,
                        'industry_id' => $conv->industry_id,
                        'user' => [
                            'id' => $otherUser->id,
                            'username' => $otherUser->username,
                            'name' => $userName,
                            'first_name' => $otherUser->first_name,
                            'last_name' => $otherUser->last_name,
                            'title' => $otherUser->title,
                            'profile_image_url' => $otherUser->profile_image_url,
                            'has_premium' => in_array($otherUser->id, $premiumUserIds),
                            'is_blocked' => in_array($otherUser->id, $blockedUserIds, true),
                        ],
                        'last_message' => $visibleLast ? [
                            'id' => $visibleLast->id,
                            'type' => $visibleLast->display_type,
                            'message' => $visibleLast->message,
                            'file_url' => $visibleLast->file_url,
                            'file_name' => $visibleLast->file_name,
                            'sender_type' => $visibleLast->sender_type,
                            'sender_id' => $visibleLast->sender_id,
                            'is_mine' => $visibleLast->sender_type === 'industry',
                            'is_seen' => $conv->isMessageSeenByOther($visibleLast, true),
                            'created_at' => $visibleLast->created_at->toISOString(),
                            'created_at_diff' => $visibleLast->created_at->diffForHumans(),
                        ] : null,
                        'is_archived' => $conv->isArchivedForIndustry(),
                        'unread_count' => $unreadCounts[$conv->id] ?? 0,
                        '_search_name' => $userName,
                        'updated_at' => $conv->updated_at->toISOString(),
                    ];
                })
                ->filter()
                ->when($status === 'unread', fn ($items) => $items->filter(fn ($item): bool => $item['unread_count'] > 0))
                ->when($search !== '', fn ($items) => $items->filter(fn ($item): bool => str_contains(mb_strtolower($item['_search_name']), mb_strtolower($search))))
                ->values()
                ->map(fn ($item) => collect($item)->except('_search_name')->all());

            return response()->json([
                'success' => true,
                'mode' => 'industry',
                'industry' => [
                    'id' => $industry->id,
                    'name' => $industry->name,
                    'logo' => $industry->logo,
                    'has_verified_badge' => (bool) $industry?->has_verified_badge,
                ],
                'data' => $data,
            ]);
        }

        // User mode: listing conversations this user has with companies/industries
        $conversations = IndustryConversation::forUser($currentUser->id)
            ->notDeletedForUser()
            ->when(
                $status === 'archived',
                fn ($q) => $q->archivedOnlyForUser(),
                fn ($q) => $q->notArchivedForUser()
            )
            ->with(['lastMessage', 'industry'])
            ->orderByDesc('updated_at')
            ->get();

        $userUnreadCounts = IndustryConversation::unreadCountsForUser($currentUser->id, $status === 'archived');
        $blockedUserIds = UserBlock::blockedUserIdsFor($currentUser->id);

        $data = $conversations
            ->map(function (IndustryConversation $conv) use ($userUnreadCounts, $blockedUserIds): ?array {
                $ind = $conv->industry;
                if (! $ind) {
                    return null;
                }

                $visibleLast = $this->visibleLastMessageFor($conv, false);

                return [
                    'id' => $conv->id,
                    'industry' => [
                        'id' => $ind->id,
                        'owner_id' => $ind->created_by,
                        'name' => $ind->name,
                        'tagline' => $ind->tagline,
                        'industry' => $ind->industry,
                        'logo' => $ind->logo,
                        'has_verified_badge' => (bool) $ind?->has_verified_badge,
                        'cover_image' => $ind->cover_image,
                        'has_premium' => (bool) $ind->has_verified_badge,
                        'is_blocked' => in_array((int) $ind->created_by, $blockedUserIds, true),
                    ],
                    'last_message' => $visibleLast ? [
                        'id' => $visibleLast->id,
                        'type' => $visibleLast->display_type,
                        'message' => $visibleLast->message,
                        'file_url' => $visibleLast->file_url,
                        'file_name' => $visibleLast->file_name,
                        'sender_type' => $visibleLast->sender_type,
                        'sender_id' => $visibleLast->sender_id,
                        'is_mine' => $visibleLast->sender_type === 'user',
                        'is_seen' => $conv->isMessageSeenByOther($visibleLast, false),
                        'created_at' => $visibleLast->created_at->toISOString(),
                        'created_at_diff' => $visibleLast->created_at->diffForHumans(),
                    ] : null,
                    'is_archived' => $conv->isArchivedForUser(),
                    'unread_count' => $userUnreadCounts[$conv->id] ?? 0,
                    '_search_name' => $ind->name,
                    'updated_at' => $conv->updated_at->toISOString(),
                ];
            })
            ->filter()
            ->when($status === 'unread', fn ($items) => $items->filter(fn ($item): bool => $item['unread_count'] > 0))
            ->when($search !== '', fn ($items) => $items->filter(fn ($item): bool => str_contains(mb_strtolower($item['_search_name']), mb_strtolower($search))))
            ->values()
            ->map(fn ($item) => collect($item)->except('_search_name')->all());

        return response()->json([
            'success' => true,
            'mode' => 'user',
            'data' => $data,
        ]);
    }

    /**
     * Start or fetch conversation with an industry (initiated by a user from the industry profile).
     */
    public function showOrCreateForUser(Request $request, Industry $industry): JsonResponse
    {
        $currentUser = $request->user();

        if ((int) $industry->created_by === (int) $currentUser->id) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot message your own industry. Manage it via your Industry Pro Dashboard.',
            ], 422);
        }

        $industry->loadMissing(['creator' => fn ($q) => $q->withTrashed()]);
        if (! $industry->creator || $industry->creator->trashed()) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot message a deleted company.',
            ], 403);
        }

        if ($this->support->isBlockedBetween($currentUser->id, (int) $industry->created_by)) {
            return response()->json([
                'success' => false,
                'message' => 'Messaging is unavailable because one of you has blocked the other.',
            ], 403);
        }

        $conversation = IndustryConversation::where('industry_id', $industry->id)
            ->where('user_id', $currentUser->id)
            ->first();

        if (! $conversation) {
            return response()->json([
                'success' => false,
                'message' => 'You cannot initiate a conversation with a company. The company must message you first.',
            ], 403);
        }

        $conversation->restoreForUser();
        $conversation->load(['lastMessage', 'industry']);

        $lastMsg = $this->visibleLastMessageFor($conversation, false);

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $conversation->id,
                'industry' => [
                    'id' => $industry->id,
                    'owner_id' => $industry->created_by,
                    'name' => $industry->name,
                    'tagline' => $industry->tagline,
                    'industry' => $industry->industry,
                    'address' => $industry->address,
                    'logo' => $industry->logo,
                    'has_verified_badge' => (bool) $industry?->has_verified_badge,
                    'cover_image' => $industry->cover_image,
                    'has_premium' => (bool) $industry->has_verified_badge,
                    'is_blocked' => false,
                    'blocked_by_me' => false,
                ],
                'last_message' => $lastMsg ? [
                    'id' => $lastMsg->id,
                    'type' => $lastMsg->display_type,
                    'message' => $lastMsg->message,
                    'sender_type' => $lastMsg->sender_type,
                    'sender_id' => $lastMsg->sender_id,
                    'created_at' => $lastMsg->created_at->toISOString(),
                ] : null,
                'unread_count' => $conversation->unreadCountForUser(),
                'is_archived' => $conversation->isArchivedForUser(),
                'updated_at' => $conversation->updated_at->toISOString(),
            ],
        ]);
    }

    /**
     * Start or fetch conversation with a user (initiated by a pro-industry user from industry dashboard or applicant).
     */
    public function showOrCreateForIndustry(Request $request, User $user): JsonResponse
    {
        $currentUser = $request->user();
        $industry = $currentUser->industry;

        if (! $industry) {
            return response()->json([
                'success' => false,
                'message' => 'You must have an industry profile to send messages as an industry.',
            ], 403);
        }

        if ($user->isShieldedFrom($currentUser)) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => 'Direct messaging with administrative accounts is not permitted.',
            ], 403);
        }

        if ($user->trashed()) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot start conversation with a deleted user.',
            ], 403);
        }

        if ($currentUser->id === $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot start conversation with yourself.',
            ], 422);
        }

        if ($this->support->isBlockedBetween($currentUser->id, $user->id)) {
            return response()->json([
                'success' => false,
                'message' => 'Messaging is unavailable because one of you has blocked the other.',
            ], 403);
        }

        $conversation = IndustryConversation::between($industry->id, $user->id);
        $conversation->restoreForIndustry();
        $conversation->load(['lastMessage', 'user' => fn ($q) => $q->withTrashed()]);

        $otherUser = $conversation->user;
        $lastMsg = $this->visibleLastMessageFor($conversation, true);

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $conversation->id,
                'industry_id' => $industry->id,
                'user' => [
                    'id' => $otherUser->id,
                    'username' => $otherUser->username,
                    'name' => trim(($otherUser->first_name ?? '').' '.($otherUser->last_name ?? '')),
                    'first_name' => $otherUser->first_name,
                    'last_name' => $otherUser->last_name,
                    'title' => $otherUser->title,
                    'profile_image_url' => $otherUser->profile_image_url,
                    'cover_image_url' => $otherUser->cover_image_url,
                    'has_premium' => $otherUser->hasVerifiedBadge(),
                ],
                'last_message' => $lastMsg ? [
                    'id' => $lastMsg->id,
                    'type' => $lastMsg->display_type,
                    'message' => $lastMsg->message,
                    'sender_type' => $lastMsg->sender_type,
                    'sender_id' => $lastMsg->sender_id,
                    'created_at' => $lastMsg->created_at->toISOString(),
                ] : null,
                'unread_count' => $conversation->unreadCountForIndustry(),
                'is_archived' => $conversation->isArchivedForIndustry(),
                'updated_at' => $conversation->updated_at->toISOString(),
            ],
        ]);
    }

    /**
     * Search users for a pro-industry account to initiate messaging with anyone.
     */
    public function searchUsers(Request $request): JsonResponse
    {
        $currentUser = $request->user();

        if (! $currentUser->industry()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'You must have an industry profile to search users for industry messaging.',
            ], 403);
        }

        $search = trim((string) $request->query('query', $request->query('search', '')));

        if (mb_strlen($search) < 2) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $escaped = $this->support->escapeLike($search);
        $blockedIds = UserBlock::blockedUserIdsFor($currentUser->id);

        $users = User::query()
            ->excludeAdmins()
            ->where('id', '!=', $currentUser->id)
            ->when($blockedIds !== [], fn ($q) => $q->whereNotIn('id', $blockedIds))
            ->whereNull('deleted_at')
            // Suspended members and members who hid their profile from search stay hidden here too.
            ->visibleToMembers()
            ->whereDoesntHave('profile', fn ($q) => $q->where('privacy_profile_visibility', 'nobody'))
            ->where(function ($q) use ($escaped): void {
                $q->where('first_name', 'like', "%{$escaped}%")
                    ->orWhere('last_name', 'like', "%{$escaped}%")
                    ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", ["%{$escaped}%"])
                    ->orWhere('title', 'like', "%{$escaped}%");
            })
            ->limit(15)
            ->get(['id', 'first_name', 'last_name', 'title', 'profile_image']);

        $premiumUserIds = User::verifiedBadgeUserIds($users->pluck('id'));

        $data = $users->map(fn (User $u): array => [
            'id' => $u->id,
            'name' => trim(($u->first_name ?? '').' '.($u->last_name ?? '')),
            'first_name' => $u->first_name,
            'last_name' => $u->last_name,
            'title' => $u->title,
            'profile_image_url' => $u->profile_image_url,
            'has_premium' => in_array($u->id, $premiumUserIds),
        ]);

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    /**
     * Unread count summary for industry dashboard.
     */
    public function unreadCount(Request $request): JsonResponse
    {
        $currentUser = $request->user();
        $mode = $request->query('mode', 'industry');
        $industry = $currentUser->industry;

        if ($mode === 'user' || ! $industry) {
            return response()->json([
                'success' => true,
                'data' => IndustryConversation::unreadSummaryForUser($currentUser->id),
            ]);
        }

        $industryUnread = IndustryConversation::unreadSummaryForIndustry($industry->id);
        $userUnread = IndustryConversation::unreadSummaryForUser($currentUser->id);

        return response()->json([
            'success' => true,
            'data' => [
                ...$industryUnread,
                'user_unread' => $userUnread,
            ],
        ]);
    }

    public function markAsRead(Request $request, IndustryConversation $conversation): JsonResponse
    {
        $currentUser = $request->user();

        if (($error = $this->authorizeConversation($conversation, $currentUser->id)) instanceof JsonResponse) {
            return $error;
        }

        if ($this->isIndustryOwner($currentUser, $conversation)) {
            $lastReadMessageId = $conversation->markAsReadForIndustry();
            $readerType = 'industry';
        } else {
            $lastReadMessageId = $conversation->markAsReadForUser();
            $readerType = 'user';
        }

        if ($lastReadMessageId !== null) {
            $otherUserId = $readerType === 'industry'
                ? (int) $conversation->user_id
                : ($conversation->industry?->created_by ? (int) $conversation->industry->created_by : null);

            event(new IndustryConversationRead(
                $conversation->id,
                $readerType,
                $currentUser->id,
                $lastReadMessageId,
                now()->toISOString(),
                $otherUserId,
            ));
        }

        $this->broadcastUnreadSummary($conversation, $currentUser);

        return response()->json(['success' => true, 'message' => 'Marked as read.']);
    }

    public function markAsUnread(Request $request, IndustryConversation $conversation): JsonResponse
    {
        $currentUser = $request->user();

        if (($error = $this->authorizeConversation($conversation, $currentUser->id)) instanceof JsonResponse) {
            return $error;
        }

        if ($this->isIndustryOwner($currentUser, $conversation)) {
            $conversation->markAsUnreadForIndustry();
        } else {
            $conversation->markAsUnreadForUser();
        }

        $this->broadcastUnreadSummary($conversation, $currentUser);

        return response()->json(['success' => true, 'message' => 'Marked as unread.']);
    }

    public function archive(Request $request, IndustryConversation $conversation): JsonResponse
    {
        $currentUser = $request->user();

        if (($error = $this->authorizeConversation($conversation, $currentUser->id)) instanceof JsonResponse) {
            return $error;
        }

        if ($this->isIndustryOwner($currentUser, $conversation)) {
            if ($conversation->isArchivedForIndustry()) {
                return response()->json(['success' => false, 'message' => 'Conversation is already archived.'], 409);
            }
            $conversation->archiveForIndustry();
        } else {
            if ($conversation->isArchivedForUser()) {
                return response()->json(['success' => false, 'message' => 'Conversation is already archived.'], 409);
            }
            $conversation->archiveForUser();
        }

        $this->broadcastUnreadSummary($conversation, $currentUser);

        return response()->json(['success' => true, 'message' => 'Archived.', 'is_archived' => true]);
    }

    public function unarchive(Request $request, IndustryConversation $conversation): JsonResponse
    {
        $currentUser = $request->user();

        if (($error = $this->authorizeConversation($conversation, $currentUser->id)) instanceof JsonResponse) {
            return $error;
        }

        if ($this->isIndustryOwner($currentUser, $conversation)) {
            if (! $conversation->isArchivedForIndustry()) {
                return response()->json(['success' => false, 'message' => 'Conversation is not archived.'], 409);
            }
            $conversation->unarchiveForIndustry();
        } else {
            if (! $conversation->isArchivedForUser()) {
                return response()->json(['success' => false, 'message' => 'Conversation is not archived.'], 409);
            }
            $conversation->unarchiveForUser();
        }

        $this->broadcastUnreadSummary($conversation, $currentUser);

        return response()->json(['success' => true, 'message' => 'Unarchived.', 'is_archived' => false]);
    }

    public function destroy(Request $request, IndustryConversation $conversation): JsonResponse
    {
        $currentUser = $request->user();

        if (($error = $this->authorizeConversation($conversation, $currentUser->id)) instanceof JsonResponse) {
            return $error;
        }

        if ($this->isIndustryOwner($currentUser, $conversation)) {
            $conversation->deleteForIndustry();
        } else {
            $conversation->deleteForUser();
        }

        $this->support->purgeClearedConversationAttachments($conversation);
        $this->broadcastUnreadSummary($conversation, $currentUser);

        return response()->json(['success' => true, 'message' => 'Deleted.']);
    }

    private function broadcastUnreadSummary(IndustryConversation $conversation, User $actor): void
    {
        $isOwner = $this->isIndustryOwner($actor, $conversation);
        $unreadCount = $isOwner ? $conversation->unreadCountForIndustry() : $conversation->unreadCountForUser();
        $unreadSummary = $isOwner
            ? IndustryConversation::unreadSummaryForIndustry($conversation->industry_id)
            : IndustryConversation::unreadSummaryForUser($conversation->user_id);

        event(new IndustryConversationUpdated(
            $conversation,
            $actor->id,
            $unreadCount,
            null,
            $unreadSummary['unread_conversation_count'],
            $unreadSummary['total_unread_messages'],
            $isOwner ? 'industry' : 'user',
        ));
    }

    private function visibleLastMessageFor(IndustryConversation $conversation, bool $forIndustry): ?IndustryMessage
    {
        $lastMessage = $conversation->lastMessage;
        if (! $lastMessage instanceof IndustryMessage) {
            return null;
        }

        $clearedId = $forIndustry
            ? $conversation->industry_cleared_message_id
            : $conversation->user_cleared_message_id;

        if ($clearedId !== null && $lastMessage->id <= $clearedId) {
            return null;
        }

        return $lastMessage;
    }

    private function authorizeConversation(IndustryConversation $conversation, int $userId): ?JsonResponse
    {
        $conversation->loadMissing(['industry' => fn ($q) => $q->withTrashed()]);
        $isOwner = (int) $conversation->industry?->created_by === $userId;
        $isUser = (int) $conversation->user_id === $userId;

        if (! $isOwner && ! $isUser) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 403);
        }

        if (($isOwner && $conversation->isDeletedForIndustry()) || ($isUser && $conversation->isDeletedForUser())) {
            return response()->json(['success' => false, 'message' => 'Conversation not found.'], 404);
        }

        return null;
    }

    protected function isIndustryOwner(User $user, IndustryConversation $conversation): bool
    {
        return (int) $conversation->industry?->created_by === (int) $user->id;
    }
}
