<?php

namespace App\Http\Controllers\Api;

use App\Enums\PlanType;
use App\Events\ConversationRead;
use App\Events\ConversationUpdated;
use App\Http\Controllers\Controller;
use App\Models\Connection;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\Messaging\MessageSupportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class ConversationController extends Controller
{
    /**
     * List conversations with optional status (archived/unread) and search filters.
     */
    public function index(Request $request): JsonResponse
    {
        $currentUser = $request->user();
        $status = trim((string) $request->query('status', ''));
        $search = trim((string) $request->query('search', ''));

        $conversations = Conversation::forUser($currentUser->id)
            ->notDeletedFor($currentUser->id)
            ->when(
                $status === 'archived',
                fn ($q) => $q->archivedOnlyFor($currentUser->id),
                fn ($q) => $q->notArchivedFor($currentUser->id)
            )
            ->with(['lastMessage', 'user1' => fn ($q) => $q->withTrashed(), 'user2' => fn ($q) => $q->withTrashed()])
            ->orderByDesc('updated_at')
            ->get();

        $unreadCounts = $this->loadUnreadCounts($conversations, $currentUser->id, $status === 'archived');
        $premiumUserIds = $this->loadPremiumUserIds($conversations, $currentUser->id);
        $blockedUserIds = UserBlock::blockedUserIdsFor($currentUser->id);

        $data = $conversations
            ->map(function (Conversation $conversation) use ($currentUser, $unreadCounts, $premiumUserIds, $blockedUserIds): ?array {
                $otherUser = $conversation->getOtherUser($currentUser->id);
                $unreadCount = $unreadCounts[$conversation->id] ?? 0;
                $lastMessage = $this->visibleLastMessageFor($conversation, $currentUser->id);

                if (! $otherUser instanceof User) {
                    return null;
                }

                return [
                    'id' => $conversation->id,
                    'user' => [
                        'id' => $otherUser->id,
                        'username' => $otherUser->username,
                        'name' => trim(($otherUser->first_name ?? '').' '.($otherUser->last_name ?? '')),
                        'profile_image_url' => $otherUser->profile_image_url,
                        'has_premium' => in_array($otherUser->id, $premiumUserIds),
                        'is_blocked' => in_array($otherUser->id, $blockedUserIds, true),
                    ],
                    'last_message' => $lastMessage instanceof Message ? [
                        'id' => $lastMessage->id,
                        'type' => $lastMessage->display_type,
                        'message' => $lastMessage->message,
                        'file_url' => $lastMessage->file_url,
                        'file_name' => $lastMessage->file_name,
                        'sender_id' => $lastMessage->sender_id,
                        'is_mine' => $lastMessage->sender_id === $currentUser->id,
                        'is_seen' => $conversation->isMessageSeenByOther($lastMessage, $currentUser->id),
                        'created_at' => $lastMessage->created_at->toISOString(),
                        'created_at_diff' => $lastMessage->created_at->diffForHumans(),
                    ] : null,
                    'is_archived' => $conversation->isArchivedFor($currentUser->id),
                    'unread_count' => $unreadCount,
                    '_search_name' => trim(($otherUser->first_name ?? '').' '.($otherUser->last_name ?? '')),
                    'updated_at' => $conversation->updated_at->toISOString(),
                ];
            })
            ->filter()
            ->when($status === 'unread', fn ($items) => $items->filter(fn ($item): bool => $item['unread_count'] > 0))
            ->when($search !== '', fn ($items) => $items->filter(fn ($item): bool => str_contains(mb_strtolower($item['_search_name']), mb_strtolower($search))))
            ->values()
            ->map(fn ($item) => collect($item)->except('_search_name')->all());

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    /**
     * Global unread summary across all conversations of the current user.
     */
    public function unreadCount(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => Conversation::unreadSummaryFor($request->user()->id),
        ]);
    }

    /**
     * Mark a conversation as read for the current user.
     */
    public function markAsRead(Request $request, Conversation $conversation): JsonResponse
    {
        if (($error = $this->authorizeConversation($request, $conversation)) instanceof JsonResponse) {
            return $error;
        }

        $currentUser = $request->user();

        $lastReadMessageId = $conversation->markAsReadFor($currentUser->id);
        if ($lastReadMessageId !== null) {
            $otherUserId = (int) $conversation->user_id_1 === (int) $currentUser->id
                ? (int) $conversation->user_id_2
                : (int) $conversation->user_id_1;

            event(new ConversationRead(
                $conversation->id,
                $currentUser->id,
                $lastReadMessageId,
                now()->toISOString(),
                $otherUserId,
            ));
        }

        $this->broadcastUnreadSummary($conversation, $currentUser);

        return response()->json([
            'success' => true,
            'message' => 'Conversation marked as read.',
        ]);
    }

    /**
     * Mark a conversation as unread for the current user.
     */
    public function markAsUnread(Request $request, Conversation $conversation): JsonResponse
    {
        if (($error = $this->authorizeConversation($request, $conversation)) instanceof JsonResponse) {
            return $error;
        }

        $currentUser = $request->user();

        $conversation->markAsUnreadFor($currentUser->id);
        $this->broadcastUnreadSummary($conversation, $currentUser);

        return response()->json([
            'success' => true,
            'message' => 'Conversation marked as unread.',
        ]);
    }

    /**
     * Archive a conversation for the current user.
     */
    public function archive(Request $request, Conversation $conversation): JsonResponse
    {
        if (($error = $this->authorizeConversation($request, $conversation)) instanceof JsonResponse) {
            return $error;
        }

        $currentUser = $request->user();

        if ($conversation->isArchivedFor($currentUser->id)) {
            return response()->json(['success' => false, 'message' => 'Conversation is already archived.'], 409);
        }

        $conversation->archiveFor($currentUser->id);
        $this->broadcastUnreadSummary($conversation, $currentUser);

        return response()->json([
            'success' => true,
            'message' => 'Conversation archived.',
            'is_archived' => true,
        ]);
    }

    /**
     * Unarchive a conversation for the current user.
     */
    public function unarchive(Request $request, Conversation $conversation): JsonResponse
    {
        if (($error = $this->authorizeConversation($request, $conversation)) instanceof JsonResponse) {
            return $error;
        }

        $currentUser = $request->user();

        if (! $conversation->isArchivedFor($currentUser->id)) {
            return response()->json(['success' => false, 'message' => 'Conversation is not archived.'], 409);
        }

        $conversation->unarchiveFor($currentUser->id);
        $this->broadcastUnreadSummary($conversation, $currentUser);

        return response()->json([
            'success' => true,
            'message' => 'Conversation unarchived.',
            'is_archived' => false,
        ]);
    }

    /**
     * Get or create a conversation with a connected user.
     */
    public function showOrCreate(Request $request, User $user, MessageSupportService $support): JsonResponse
    {
        $currentUser = $request->user();

        if ($user->isShieldedFrom($currentUser)) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'message' => $user->hasRole('admin')
                    ? 'Direct messaging with administrative accounts is not permitted.'
                    : 'This member is not available.',
            ], 403);
        }

        if ($currentUser->id === $user->id) {
            return response()->json(['success' => false, 'message' => 'Cannot start conversation with yourself.'], 422);
        }

        if ($support->isBlockedBetween($currentUser->id, $user->id)) {
            return response()->json([
                'success' => false,
                'message' => 'Messaging is unavailable because one of you has blocked the other.',
            ], 403);
        }

        $connected = Connection::query()
            ->accepted()
            ->where(function ($q) use ($currentUser, $user): void {
                $q->where('sender_id', $currentUser->id)->where('receiver_id', $user->id)
                    ->orWhere('sender_id', $user->id)->where('receiver_id', $currentUser->id);
            })
            ->exists();

        $canDirectMessage = $this->isProIndustryUser($currentUser) || $this->isProIndustryUser($user);

        if (! $connected && ! $canDirectMessage) {
            return response()->json(['success' => false, 'message' => 'You must be connected to start a conversation.'], 403);
        }

        $conversation = Conversation::betweenUsers($currentUser->id, $user->id);

        $conversation->restoreFor($currentUser->id);

        $conversation->load(['lastMessage', 'user1' => fn ($q) => $q->withTrashed(), 'user2' => fn ($q) => $q->withTrashed()]);

        $otherUser = $conversation->getOtherUser($currentUser->id);
        $unreadCount = $conversation->unreadCountFor($currentUser->id);
        $lastMessage = $this->visibleLastMessageFor($conversation, $currentUser->id);

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $conversation->id,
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
                'last_message' => $lastMessage instanceof Message ? [
                    'id' => $lastMessage->id,
                    'type' => $lastMessage->display_type,
                    'message' => $lastMessage->message,
                    'file_url' => $lastMessage->file_url,
                    'file_name' => $lastMessage->file_name,
                    'sender_id' => $lastMessage->sender_id,
                    'created_at' => $lastMessage->created_at->toISOString(),
                ] : null,
                'unread_count' => $unreadCount,
                'is_archived' => $conversation->isArchivedFor($currentUser->id),
                'updated_at' => $conversation->updated_at->toISOString(),
            ],
        ]);
    }

    /**
     * Delete a conversation for the current user only.
     *
     * The other participant keeps full access to the conversation and its history.
     * The conversation reappears for the deleting user when the other party sends
     * a new message or when they open it again via show-or-create, but every
     * message created before the deletion stays permanently hidden from them.
     */
    public function destroy(Request $request, Conversation $conversation, MessageSupportService $support): JsonResponse
    {
        if (($error = $this->authorizeConversation($request, $conversation)) instanceof JsonResponse) {
            return $error;
        }

        $currentUser = $request->user();

        $conversation->deleteFor($currentUser->id);
        $support->purgeClearedConversationAttachments($conversation);
        $this->broadcastUnreadSummary($conversation, $currentUser);

        return response()->json([
            'success' => true,
            'message' => 'Conversation deleted successfully.',
        ]);
    }

    /**
     * Sync refreshed global unread counts for the acting user across open tabs.
     */
    private function broadcastUnreadSummary(Conversation $conversation, User $user): void
    {
        $unreadSummary = Conversation::unreadSummaryFor($user->id);

        event(new ConversationUpdated(
            $conversation,
            $user,
            $conversation->unreadCountFor($user->id),
            null,
            $unreadSummary['unread_conversation_count'],
            $unreadSummary['total_unread_messages'],
        ));
    }

    /**
     * The conversation's last message, unless it was cleared by the user's
     * earlier deletion of the conversation.
     */
    private function visibleLastMessageFor(Conversation $conversation, int $userId): ?Message
    {
        $lastMessage = $conversation->lastMessage;

        if (! $lastMessage) {
            return null;
        }

        $clearedMessageId = $conversation->clearedMessageIdFor($userId);

        if ($clearedMessageId !== null && $lastMessage->id <= $clearedMessageId) {
            return null;
        }

        return $lastMessage;
    }

    /**
     * Authorize that the current user participates in the conversation
     * and has not deleted it from their side.
     */
    private function authorizeConversation(Request $request, Conversation $conversation): ?JsonResponse
    {
        $currentUser = $request->user();

        if ($conversation->user_id_1 !== $currentUser->id && $conversation->user_id_2 !== $currentUser->id) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 403);
        }

        if ($conversation->isDeletedFor($currentUser->id)) {
            return response()->json(['success' => false, 'message' => 'Conversation not found.'], 404);
        }

        return null;
    }

    /**
     * Load ids of users with an active subscription or industry account among conversation partners.
     *
     * @param  Collection  $conversations
     */
    private function loadPremiumUserIds($conversations, int $currentUserId): array
    {
        $userIds = $conversations
            ->map(fn (Conversation $conversation) => $conversation->getOtherUser($currentUserId)?->id)
            ->filter()
            ->unique()
            ->values();

        return User::verifiedBadgeUserIds($userIds);
    }

    protected function isProIndustryUser(User $user): bool
    {
        return $user->tier === 'pro_industry'
            || $user->industry()->exists()
            || $user->hasActiveSubscription(PlanType::INDUSTRY);
    }

    /**
     * Load unread message counts per conversation for a user.
     *
     * @param  Collection  $conversations
     */
    private function loadUnreadCounts($conversations, int $userId, bool $includeArchived = false): array
    {
        if ($conversations->isEmpty()) {
            return [];
        }

        return Conversation::unreadCountsFor($userId, $includeArchived);
    }
}
