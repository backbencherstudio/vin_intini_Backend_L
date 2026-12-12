<?php

namespace App\Http\Controllers\Api;

use App\Enums\PlanType;
use App\Events\ArchivedConversationUpdated;
use App\Events\ConversationRead;
use App\Events\ConversationUpdated;
use App\Events\MessageDeleted;
use App\Events\MessageReactionChanged;
use App\Http\Controllers\Controller;
use App\Models\Connection;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\Messaging\MessageDeliveryService;
use App\Services\Messaging\MessageSupportService;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MessageController extends Controller
{
    public function __construct(
        protected MessageSupportService $support
    ) {}

    /**
     * List paginated messages of a conversation.
     */
    public function index(Request $request, Conversation $conversation): JsonResponse
    {
        $currentUser = $request->user();

        if (($error = $this->authorizeConversation($conversation, $currentUser->id)) instanceof JsonResponse) {
            return $error;
        }

        $validated = $request->validate([
            'after_id' => 'sometimes|integer|min:0',
            'mark_read' => 'sometimes|boolean',
        ]);
        $afterId = $validated['after_id'] ?? null;
        $shouldMarkRead = $request->boolean('mark_read', true)
            && $afterId === null
            && ! $request->filled('cursor');

        if ($shouldMarkRead) {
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
        }

        $messages = $conversation->visibleMessagesFor($currentUser->id)
            ->with([
                'sender' => fn ($q) => $q->select(['id', 'first_name', 'last_name', 'title', 'profile_image'])->withTrashed(),
                'replyTo.sender' => fn ($q) => $q->select(['id', 'first_name', 'last_name'])->withTrashed(),
                'reactions.user' => fn ($q) => $q->select(['id', 'first_name', 'last_name'])->withTrashed(),
            ])
            ->when(
                $afterId !== null,
                fn ($query) => $query->where('messages.id', '>', $afterId)->orderBy('messages.id'),
                fn ($query) => $query->orderByDesc('messages.id')
            )
            ->cursorPaginate(50);

        $conversation->load(['user1' => fn ($q) => $q->withTrashed(), 'user2' => fn ($q) => $q->withTrashed()]);
        $otherUser = $conversation->getOtherUser($currentUser->id);

        $isConnected = false;

        if ($otherUser instanceof User && ! $otherUser->trashed()) {
            $isConnected = Connection::query()
                ->accepted()
                ->where(function ($query) use ($currentUser, $otherUser): void {
                    $query->where('sender_id', $currentUser->id)->where('receiver_id', $otherUser->id)
                        ->orWhere('sender_id', $otherUser->id)->where('receiver_id', $currentUser->id);
                })
                ->exists();
        }

        $messageItems = collect($messages->items());

        $effectiveConnected = $isConnected
            || $this->isProIndustryUser($currentUser)
            || ($otherUser instanceof User && $this->isProIndustryUser($otherUser));

        if ($afterId === null) {
            $messageItems = $messageItems->reverse();
        }

        $data = $messageItems->values()->map(fn (Message $message): array => [
            'id' => $message->id,
            'conversation_id' => $message->conversation_id,
            'sender_id' => $message->sender_id,
            'is_mine' => $message->sender_id === $currentUser->id,
            'is_seen' => $conversation->isMessageSeenByOther($message, $currentUser->id),
            'type' => $message->type,
            'message' => $message->message,
            'file_url' => $message->file_url,
            'file_name' => $message->file_name,
            'file_size' => $message->file_size,
            'file_extension' => $message->file_extension,
            'file_category' => $message->file_category,
            'duration' => $message->duration,
            'reply_to' => $this->replyPreview($message->replyTo, $currentUser->id),
            'reactions' => $this->support->reactionSummary($message->reactions),
            'my_reaction' => $message->reactions->firstWhere('user_id', $currentUser->id)?->reaction,
            'created_at' => $message->created_at->toISOString(),
        ])->values();

        if ($shouldMarkRead) {
            $unreadSummary = Conversation::unreadSummaryFor($currentUser->id);

            event(new ConversationUpdated(
                $conversation,
                $currentUser,
                0,
                null,
                $unreadSummary['unread_conversation_count'],
                $unreadSummary['total_unread_messages'],
            ));
            $unreadCount = 0;
        } else {
            $unreadCount = $conversation->unreadCountFor($currentUser->id, true);
        }

        $blockStatus = $otherUser instanceof User
            ? $this->support->blockPairStatus($currentUser->id, $otherUser->id)
            : ['is_blocked' => false, 'blocked_by_me' => false];
        $blockedByMe = $blockStatus['blocked_by_me'];
        $isBlocked = $blockStatus['is_blocked'];
        $otherLastReadMessageId = $otherUser instanceof User
            ? $conversation->lastReadMessageIdFor($otherUser->id)
            : null;

        return response()->json([
            'success' => true,
            'unread_count' => $unreadCount,
            'other_user' => $otherUser instanceof User ? [
                'id' => $otherUser->id,
                'username' => $otherUser->username,
                'name' => trim(($otherUser->first_name ?? '').' '.($otherUser->last_name ?? '')),
                'first_name' => $otherUser->first_name,
                'last_name' => $otherUser->last_name,
                'title' => $otherUser->title,
                'profile_image_url' => $otherUser->profile_image_url,
                'cover_image_url' => $otherUser->cover_image_url,
                'has_premium' => $otherUser->hasVerifiedBadge(),
                'is_connected' => $effectiveConnected,
                'is_blocked' => $isBlocked,
                'blocked_by_me' => $blockedByMe,
                'other_last_read_message_id' => $otherLastReadMessageId,
            ] : null,
            'data' => $data,
            'next_cursor' => $messages->nextCursor()?->encode(),
            'has_more' => $messages->hasMorePages(),
        ]);
    }

    /**
     * Create and send a new message in a conversation.
     */
    public function store(Request $request, Conversation $conversation, MessageDeliveryService $deliveryService): JsonResponse
    {
        $currentUser = $request->user();

        if (($error = $this->authorizeConversation($conversation, $currentUser->id)) instanceof JsonResponse) {
            return $error;
        }

        $conversation->load(['user1' => fn ($q) => $q->withTrashed(), 'user2' => fn ($q) => $q->withTrashed()]);
        $otherUser = $conversation->getOtherUser($currentUser->id);

        if (! $otherUser instanceof User || $otherUser->trashed()) {
            return response()->json(['success' => false, 'message' => 'Cannot send messages to a deleted user.'], 403);
        }

        if (! $otherUser->isVisibleToMembers()) {
            return response()->json(['success' => false, 'message' => 'This member is not available.'], 403);
        }

        if (($error = $this->ensureNotBlocked($currentUser->id, $otherUser->id)) instanceof JsonResponse) {
            return $error;
        }

        $isConnected = Connection::query()
            ->accepted()
            ->where(function ($query) use ($currentUser, $otherUser): void {
                $query->where('sender_id', $currentUser->id)->where('receiver_id', $otherUser->id)
                    ->orWhere('sender_id', $otherUser->id)->where('receiver_id', $currentUser->id);
            })
            ->exists();

        $canDirectMessage = $this->isProIndustryUser($currentUser) || $this->isProIndustryUser($otherUser);

        if (! $isConnected && ! $canDirectMessage) {
            return response()->json(['success' => false, 'message' => 'You must be connected to message this user.'], 403);
        }

        $validated = $request->validate([
            'type' => 'required|in:text,voice,file,image,video',
            'message' => 'required_if:type,text|nullable|string|max:5000',
            'file' => [
                'required_if:type,file',
                'required_if:type,voice',
                'required_if:type,image',
                'required_if:type,video',
                'nullable',
                'file',
                'max:102400',
                fn (string $attribute, mixed $value, Closure $fail) => $this->support->validateUploadedFile(
                    $value,
                    $fail,
                    is_string($request->input('type')) ? $request->input('type') : null
                ),
            ],
            'duration' => 'nullable|integer|min:0',
            'reply_to_id' => [
                'nullable',
                'integer',
                function (string $attribute, mixed $value, Closure $fail) use ($conversation, $currentUser): void {
                    if ($value && ! $conversation->visibleMessagesFor($currentUser->id)->where('id', $value)->exists()) {
                        $fail('The replied message does not exist in this conversation.');
                    }
                },
            ],
        ]);

        $extractedDuration = null;
        if ($request->hasFile('file')) {
            $file = $request->file('file');
            if (($validated['duration'] ?? null) === null && $this->support->isMediaFile($file)) {
                $extractedDuration = $this->support->extractMediaDuration($file);
            }
        }

        $message = $deliveryService->sendMessage(
            $conversation,
            $currentUser,
            $otherUser,
            $validated,
            $request->file('file'),
            $extractedDuration
        );

        return response()->json([
            'success' => true,
            'message' => 'Message sent successfully.',
            'data' => [
                'id' => $message->id,
                'conversation_id' => $message->conversation_id,
                'sender_id' => $message->sender_id,
                'is_mine' => $message->sender_id === $currentUser->id,
                'is_seen' => false,
                'type' => $message->type,
                'message' => $message->message,
                'file_url' => $message->file_url,
                'file_name' => $message->file_name,
                'file_size' => $message->file_size,
                'file_extension' => $message->file_extension,
                'file_category' => $message->file_category,
                'duration' => $message->duration,
                'reply_to' => $this->replyPreview($message->replyTo, $currentUser->id),
                'created_at' => $message->created_at->toISOString(),
            ],
        ], 201);
    }

    /**
     * Download a message attachment if the caller participates and has not cleared it.
     */
    public function download(Request $request, Message $message): StreamedResponse|JsonResponse
    {
        $currentUser = $request->user();

        if (($error = $this->authorizeMessage($message, $currentUser->id)) instanceof JsonResponse) {
            return $error;
        }

        $clearedId = $message->conversation->clearedMessageIdFor($currentUser->id);
        if ($clearedId !== null && $message->id <= $clearedId) {
            return response()->json(['success' => false, 'message' => 'Message not found.'], 404);
        }

        if (! $message->file_path || ! Storage::disk('public')->exists($message->file_path)) {
            return response()->json(['success' => false, 'message' => 'Attachment not found.'], 404);
        }

        $downloadName = $this->support->resolveDownloadFilename($message->file_name, $message->file_path);

        return Storage::disk('public')->download($message->file_path, $downloadName);
    }

    /**
     * Add, change or remove the user's reaction on a message.
     */
    public function react(Request $request, Message $message): JsonResponse
    {
        $currentUser = $request->user();

        if (($error = $this->authorizeReactionTarget($message, $currentUser->id)) instanceof JsonResponse) {
            return $error;
        }

        $validated = $request->validate([
            'reaction' => [
                'required',
                'string',
                'max:50',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! $this->support->isSingleEmoji($value)) {
                        $fail('The reaction must be a single emoji.');
                    }
                },
            ],
        ]);

        $reaction = $message->reactions()->where('user_id', $currentUser->id)->first();

        if ($reaction && $reaction->reaction === $validated['reaction']) {
            $reaction->delete();
            $changed = null;
        } elseif ($reaction) {
            $reaction->update(['reaction' => $validated['reaction']]);
            $changed = $validated['reaction'];
        } else {
            try {
                $message->reactions()->create([
                    'user_id' => $currentUser->id,
                    'reaction' => $validated['reaction'],
                ]);
            } catch (UniqueConstraintViolationException) {
                $message->reactions()->where('user_id', $currentUser->id)->update([
                    'reaction' => $validated['reaction'],
                ]);
            }
            $changed = $validated['reaction'];
        }

        $message->load('reactions.user:id,first_name,last_name');

        $reactions = $this->support->reactionSummary($message->reactions);

        event(new MessageReactionChanged($message, $changed, $reactions, $currentUser->id));

        return response()->json([
            'success' => true,
            'message' => $changed ? 'Reaction added.' : 'Reaction removed.',
            'my_reaction' => $changed,
            'reactions' => $reactions,
        ]);
    }

    /**
     * Remove the user's reaction from a message.
     */
    public function unreact(Request $request, Message $message): JsonResponse
    {
        $currentUser = $request->user();

        if (($error = $this->authorizeReactionTarget($message, $currentUser->id)) instanceof JsonResponse) {
            return $error;
        }

        $message->reactions()->where('user_id', $currentUser->id)->delete();

        $message->load('reactions.user:id,first_name,last_name');

        $reactions = $this->support->reactionSummary($message->reactions);

        event(new MessageReactionChanged($message, null, $reactions, $currentUser->id));

        return response()->json([
            'success' => true,
            'message' => 'Reaction removed.',
            'my_reaction' => null,
            'reactions' => $reactions,
        ]);
    }

    /**
     * Build a compact preview of the replied message.
     */
    private function replyPreview(?Message $message, ?int $viewerId = null): ?array
    {
        if (! $message instanceof Message) {
            return null;
        }

        return [
            'id' => $message->id,
            'sender_id' => $message->sender_id,
            'is_mine' => $viewerId !== null && (int) $message->sender_id === $viewerId,
            'sender_name' => trim(($message->sender?->first_name ?? '').' '.($message->sender?->last_name ?? '')),
            'type' => $message->type,
            'message' => $message->message,
            'file_url' => $message->file_url,
            'file_name' => $message->file_name,
            'file_category' => $message->file_category,
            'created_at' => $message->created_at?->toISOString(),
        ];
    }

    /**
     * Check if a user is a participant of a conversation.
     */
    private function isParticipant(int $userId, int $conversationId): bool
    {
        return Conversation::where('id', $conversationId)
            ->where(fn ($query) => $query->where('user_id_1', $userId)->orWhere('user_id_2', $userId))
            ->exists();
    }

    /**
     * Delete a message if the user is its sender.
     */
    public function destroy(Request $request, Message $message): JsonResponse
    {
        $currentUser = $request->user();

        if (($error = $this->authorizeMessage($message, $currentUser->id)) instanceof JsonResponse) {
            return $error;
        }

        if ($message->sender_id !== $currentUser->id) {
            return response()->json([
                'success' => false,
                'message' => 'You can only delete your own messages.',
            ], 403);
        }

        $message->delete();

        event(new MessageDeleted($message->id, $message->conversation_id));

        $conversation = $message->conversation;

        if ($conversation->last_message_id === $message->id) {
            $conversation->update(['last_message_id' => $conversation->messages()->max('id')]);
        }

        $otherUser = $conversation->getOtherUser($currentUser->id);

        if ($otherUser && ! $conversation->isDeletedFor($otherUser->id)) {
            if (! $conversation->isArchivedFor($otherUser->id)) {
                $unreadSummary = Conversation::unreadSummaryFor($otherUser->id);

                event(new ConversationUpdated(
                    $conversation,
                    $otherUser,
                    $conversation->unreadCountFor($otherUser->id),
                    null,
                    $unreadSummary['unread_conversation_count'],
                    $unreadSummary['total_unread_messages'],
                ));
            } else {
                event(new ArchivedConversationUpdated(
                    $conversation,
                    $otherUser,
                    $conversation->unreadCountFor($otherUser->id, true),
                    null,
                ));
            }
        }

        $actorUnreadSummary = Conversation::unreadSummaryFor($currentUser->id);
        event(new ConversationUpdated(
            $conversation,
            $currentUser,
            $conversation->unreadCountFor($currentUser->id),
            null,
            $actorUnreadSummary['unread_conversation_count'],
            $actorUnreadSummary['total_unread_messages'],
        ));

        return response()->json([
            'success' => true,
            'message' => 'Message deleted successfully.',
        ]);
    }

    /**
     * Authorize that the user participates in the message's conversation
     * and has not deleted the conversation from their side.
     */
    private function authorizeMessage(Message $message, int $userId): ?JsonResponse
    {
        if (! $this->isParticipant($userId, $message->conversation_id)) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 403);
        }

        if ($message->conversation->isDeletedFor($userId)) {
            return response()->json(['success' => false, 'message' => 'Conversation not found.'], 404);
        }

        return null;
    }

    private function authorizeReactionTarget(Message $message, int $userId): ?JsonResponse
    {
        if (($error = $this->authorizeMessage($message, $userId)) instanceof JsonResponse) {
            return $error;
        }

        $clearedId = $message->conversation->clearedMessageIdFor($userId);
        if ($clearedId !== null && $message->id <= $clearedId) {
            return response()->json(['success' => false, 'message' => 'Message not found.'], 404);
        }

        $otherUser = $message->conversation->getOtherUser($userId);
        if ($otherUser instanceof User) {
            return $this->ensureNotBlocked($userId, $otherUser->id);
        }

        return null;
    }

    /**
     * Authorize that the user participates in the conversation
     * and has not deleted it from their side.
     */
    private function authorizeConversation(Conversation $conversation, int $userId): ?JsonResponse
    {
        if ($conversation->user_id_1 !== $userId && $conversation->user_id_2 !== $userId) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 403);
        }

        if ($conversation->isDeletedFor($userId)) {
            return response()->json(['success' => false, 'message' => 'Conversation not found.'], 404);
        }

        return null;
    }

    private function ensureNotBlocked(int $userId, int $otherUserId): ?JsonResponse
    {
        if ($otherUserId > 0 && $this->support->isBlockedBetween($userId, $otherUserId)) {
            return response()->json([
                'success' => false,
                'message' => 'Messaging is unavailable because one of you has blocked the other.',
            ], 403);
        }

        return null;
    }

    protected function isProIndustryUser($user): bool
    {
        if (! $user) {
            return false;
        }

        return $user->tier === 'pro_industry'
            || $user->industry()->exists()
            || $user->hasActiveSubscription(PlanType::INDUSTRY);
    }
}
