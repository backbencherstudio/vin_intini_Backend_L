<?php

namespace App\Http\Controllers\Api;

use App\Events\ArchivedIndustryConversationUpdated;
use App\Events\IndustryConversationRead;
use App\Events\IndustryConversationUpdated;
use App\Events\IndustryMessageDeleted;
use App\Events\IndustryMessageReactionChanged;
use App\Events\IndustryMessageSent;
use App\Http\Controllers\Controller;
use App\Models\IndustryConversation;
use App\Models\IndustryMessage;
use App\Models\IndustryMessageReaction;
use App\Models\User;
use App\Models\UserBlock;
use App\Notifications\NewIndustryMessageNotification;
use App\Services\Media\OptimizedImageUploadService;
use App\Services\Messaging\MessageSupportService;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class IndustryMessageController extends Controller
{
    public function __construct(
        protected MessageSupportService $support
    ) {}

    /**
     * List paginated messages of an industry conversation.
     */
    public function index(Request $request, IndustryConversation $conversation): JsonResponse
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

        $isIndustryOwner = $this->isIndustryOwner($currentUser, $conversation);

        if ($isIndustryOwner) {
            $lastReadMessageId = $shouldMarkRead ? $conversation->markAsReadForIndustry() : null;
            $messagesQuery = $conversation->visibleMessagesForIndustry();
        } else {
            $lastReadMessageId = $shouldMarkRead ? $conversation->markAsReadForUser() : null;
            $messagesQuery = $conversation->visibleMessagesForUser();
        }

        if ($shouldMarkRead && $lastReadMessageId !== null) {
            $otherUserId = $isIndustryOwner
                ? (int) $conversation->user_id
                : ($conversation->industry?->created_by ? (int) $conversation->industry->created_by : null);

            event(new IndustryConversationRead(
                $conversation->id,
                $isIndustryOwner ? 'industry' : 'user',
                $currentUser->id,
                $lastReadMessageId,
                now()->toISOString(),
                $otherUserId,
            ));

            $unreadSummary = $isIndustryOwner
                ? IndustryConversation::unreadSummaryForIndustry($conversation->industry_id)
                : IndustryConversation::unreadSummaryForUser($conversation->user_id);

            event(new IndustryConversationUpdated(
                $conversation,
                $currentUser->id,
                $isIndustryOwner ? $conversation->unreadCountForIndustry() : $conversation->unreadCountForUser(),
                null,
                $unreadSummary['unread_conversation_count'],
                $unreadSummary['total_unread_messages'],
                $isIndustryOwner ? 'industry' : 'user',
            ));
        }

        $messages = $messagesQuery
            ->with([
                'sender' => fn ($q) => $q->select(['id', 'first_name', 'last_name', 'title', 'profile_image'])->withTrashed(),
                'replyTo.sender' => fn ($q) => $q->select(['id', 'first_name', 'last_name'])->withTrashed(),
                'reactions.user' => fn ($q) => $q->select(['id', 'first_name', 'last_name'])->withTrashed(),
            ])
            ->when(
                $afterId !== null,
                fn ($query) => $query->where('industry_messages.id', '>', $afterId)->orderBy('industry_messages.id'),
                fn ($query) => $query->orderByDesc('industry_messages.id')
            )
            ->cursorPaginate(50);

        $conversation->load([
            'industry' => fn ($q) => $q->withTrashed(),
            'user' => fn ($q) => $q->withTrashed(),
        ]);
        $otherUser = $conversation->user;
        $industry = $conversation->industry;

        $messageItems = collect($messages->items());

        if ($afterId === null) {
            $messageItems = $messageItems->reverse();
        }

        $data = $messageItems->values()->map(function (IndustryMessage $message) use ($currentUser, $isIndustryOwner, $conversation): array {
            $isMine = $isIndustryOwner
                ? ($message->sender_type === 'industry')
                : ($message->sender_type === 'user');

            return [
                'id' => $message->id,
                'conversation_id' => $message->industry_conversation_id,
                'sender_type' => $message->sender_type,
                'sender_id' => $message->sender_id,
                'is_mine' => $isMine,
                'is_seen' => $conversation->isMessageSeenByOther($message, $isIndustryOwner),
                'type' => $message->type,
                'message' => $message->message,
                'file_url' => $message->file_url,
                'file_name' => $message->file_name,
                'file_size' => $message->file_size,
                'file_extension' => $message->file_extension,
                'file_category' => $message->file_category,
                'duration' => $message->duration,
                'reply_to' => $this->replyPreview($message->replyTo, $currentUser->id, $isIndustryOwner),
                'reactions' => $this->support->reactionSummary($message->reactions),
                'my_reaction' => $message->reactions->firstWhere('user_id', $currentUser->id)?->reaction,
                'created_at' => $message->created_at->toISOString(),
            ];
        })->values();

        $partnerUserId = $isIndustryOwner ? $otherUser?->id : (int) ($industry?->created_by ?? 0);
        $isBlocked = $partnerUserId ? $this->support->isBlockedBetween($currentUser->id, $partnerUserId) : false;
        $blockedByMe = $partnerUserId
            ? UserBlock::where('blocker_id', $currentUser->id)->where('blocked_id', $partnerUserId)->exists()
            : false;

        $participantInfo = $isIndustryOwner ? [
            'user' => $otherUser ? [
                'id' => $otherUser->id,
                'username' => $otherUser->username,
                'name' => trim(($otherUser->first_name ?? '').' '.($otherUser->last_name ?? '')),
                'first_name' => $otherUser->first_name,
                'last_name' => $otherUser->last_name,
                'title' => $otherUser->title,
                'profile_image_url' => $otherUser->profile_image_url,
                'cover_image_url' => $otherUser->cover_image_url,
                'has_premium' => $otherUser->hasVerifiedBadge(),
                'is_blocked' => $isBlocked,
                'blocked_by_me' => $blockedByMe,
                'other_last_read_message_id' => $conversation->user_last_read_message_id,
            ] : null,
            'mode' => 'industry',
        ] : [
            'industry' => [
                'id' => $industry?->id ?? $conversation->industry_id,
                'owner_id' => $industry?->created_by,
                'name' => $industry?->name ?? 'Deleted Company',
                'tagline' => $industry?->tagline,
                'industry' => $industry?->industry,
                'address' => $industry?->address,
                'logo' => $industry?->logo,
                'cover_image' => $industry?->cover_image,
                'has_premium' => true,
                'is_blocked' => $isBlocked,
                'blocked_by_me' => $blockedByMe,
                'other_last_read_message_id' => $conversation->industry_last_read_message_id,
            ],
            'mode' => 'user',
        ];

        $unreadCount = $isIndustryOwner
            ? $conversation->unreadCountForIndustry(true)
            : $conversation->unreadCountForUser(true);

        return response()->json([
            'success' => true,
            'unread_count' => $unreadCount,
            ...$participantInfo,
            'data' => $data,
            'next_cursor' => $messages->nextCursor()?->encode(),
            'has_more' => $messages->hasMorePages(),
        ]);
    }

    /**
     * Send a new message in an industry conversation.
     */
    public function store(Request $request, IndustryConversation $conversation, OptimizedImageUploadService $imageUploadService): JsonResponse
    {
        $currentUser = $request->user();

        if (($error = $this->authorizeConversation($conversation, $currentUser->id)) instanceof JsonResponse) {
            return $error;
        }

        $conversation->loadMissing([
            'industry' => fn ($q) => $q->withTrashed()->with(['creator' => fn ($cq) => $cq->withTrashed()]),
            'user' => fn ($q) => $q->withTrashed(),
        ]);

        $isIndustryOwner = $this->isIndustryOwner($currentUser, $conversation);
        $senderType = $isIndustryOwner ? 'industry' : 'user';
        $partnerUserId = $isIndustryOwner ? (int) $conversation->user_id : (int) ($conversation->industry?->created_by ?? 0);

        if ($isIndustryOwner && (! $conversation->user || $conversation->user->trashed())) {
            return response()->json(['success' => false, 'message' => 'Cannot send messages to a deleted user.'], 403);
        }

        if (! $isIndustryOwner && (! $conversation->industry || $conversation->industry->trashed() || ! $conversation->industry->creator || $conversation->industry->creator->trashed())) {
            return response()->json(['success' => false, 'message' => 'Cannot send messages to a deleted company.'], 403);
        }

        if (($error = $this->ensureNotBlocked($currentUser->id, $partnerUserId)) instanceof JsonResponse) {
            return $error;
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
                function (string $attribute, mixed $value, Closure $fail) use ($conversation, $request): void {
                    $user = $request->user();
                    $isOwner = $user && $this->isIndustryOwner($user, $conversation);
                    $query = $isOwner
                        ? $conversation->visibleMessagesForIndustry()
                        : $conversation->visibleMessagesForUser();
                    if ($value && ! $query->where('id', $value)->exists()) {
                        $fail('The replied message does not exist in this conversation.');
                    }
                },
            ],
        ]);

        $path = null;
        $data = [
            'industry_conversation_id' => $conversation->id,
            'sender_type' => $senderType,
            'sender_id' => $currentUser->id,
            'reply_to_id' => $validated['reply_to_id'] ?? null,
            'type' => $validated['type'],
            'message' => $validated['message'] ?? null,
            'duration' => $validated['duration'] ?? null,
        ];

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $storedMeta = $imageUploadService->storeWithMetadata($file, 'industry-conversations/'.$conversation->id);
            $path = $storedMeta['path'];
            $data['file_path'] = $storedMeta['path'];
            $data['file_name'] = $storedMeta['name'];
            $data['file_size'] = $storedMeta['size'];

            if (($data['duration'] ?? null) === null && $this->support->isMediaFile($file)) {
                $data['duration'] = $this->support->extractMediaDuration($file);
            }
        }

        try {
            /** @var IndustryMessage $message */
            $message = DB::transaction(function () use ($data, $conversation): IndustryMessage {
                $newMessage = IndustryMessage::create($data);

                $conversation->restoreForIndustry();
                $conversation->restoreForUser();
                $conversation->update(['last_message_id' => $newMessage->id]);

                return $newMessage;
            });

            $message->load('replyTo.sender:id,first_name,last_name');

            event(new IndustryMessageSent($message));

            // Notify the recipient unless they archived the conversation
            $receiverId = $isIndustryOwner ? (int) $conversation->user_id : (int) $conversation->industry->created_by;
            $recipientArchived = $isIndustryOwner
                ? $conversation->isArchivedForUser()
                : $conversation->isArchivedForIndustry();

            if (! $recipientArchived && $receiverId > 0) {
                $unreadCount = $isIndustryOwner ? $conversation->unreadCountForUser() : $conversation->unreadCountForIndustry();
                $unreadSummary = $isIndustryOwner
                    ? IndustryConversation::unreadSummaryForUser($conversation->user_id)
                    : IndustryConversation::unreadSummaryForIndustry($conversation->industry_id);

                event(new IndustryConversationUpdated(
                    $conversation,
                    $receiverId,
                    $unreadCount,
                    $message,
                    $unreadSummary['unread_conversation_count'],
                    $unreadSummary['total_unread_messages'],
                    $isIndustryOwner ? 'user' : 'industry',
                ));

                $recipient = $isIndustryOwner ? $conversation->user : User::find($receiverId);
                if ($recipient instanceof User) {
                    $recipient->notify(new NewIndustryMessageNotification($message));
                }
            } elseif ($recipientArchived && $receiverId > 0) {
                $unreadCount = $isIndustryOwner
                    ? $conversation->unreadCountForUser(true)
                    : $conversation->unreadCountForIndustry(true);

                event(new ArchivedIndustryConversationUpdated(
                    $conversation,
                    $receiverId,
                    $unreadCount,
                    $message,
                    $isIndustryOwner ? 'user' : 'industry',
                ));
            }
        } catch (\Throwable $e) {
            if ($path && Storage::disk('public')->exists($path)) {
                Storage::disk('public')->delete($path);
            }

            throw $e;
        }

        return response()->json([
            'success' => true,
            'message' => 'Message sent successfully.',
            'data' => [
                'id' => $message->id,
                'conversation_id' => $message->industry_conversation_id,
                'sender_type' => $message->sender_type,
                'sender_id' => $message->sender_id,
                'is_mine' => true,
                'is_seen' => false,
                'type' => $message->type,
                'message' => $message->message,
                'file_url' => $message->file_url,
                'file_name' => $message->file_name,
                'file_size' => $message->file_size,
                'file_extension' => $message->file_extension,
                'file_category' => $message->file_category,
                'duration' => $message->duration,
                'reply_to' => $this->replyPreview($message->replyTo, $currentUser->id, $isIndustryOwner),
                'created_at' => $message->created_at->toISOString(),
            ],
        ], 201);
    }

    /**
     * Download an industry message attachment if the caller participates and has not cleared it.
     */
    public function download(Request $request, IndustryMessage $message): StreamedResponse|JsonResponse
    {
        $currentUser = $request->user();
        $conversation = $message->conversation;

        if (($error = $this->authorizeConversation($conversation, $currentUser->id)) instanceof JsonResponse) {
            return $error;
        }

        $clearedId = $this->isIndustryOwner($currentUser, $conversation)
            ? $conversation->industry_cleared_message_id
            : $conversation->user_cleared_message_id;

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
     * Delete an industry message.
     */
    public function destroy(Request $request, IndustryMessage $message): JsonResponse
    {
        $currentUser = $request->user();
        $conversation = $message->conversation;

        if (($error = $this->authorizeConversation($conversation, $currentUser->id)) instanceof JsonResponse) {
            return $error;
        }

        $isIndustryOwner = $this->isIndustryOwner($currentUser, $conversation);

        // Can delete if sent by this user or if industry owner deleting an industry message
        $canDelete = ($message->sender_id === $currentUser->id)
            || ($isIndustryOwner && $message->sender_type === 'industry');

        if (! $canDelete) {
            return response()->json([
                'success' => false,
                'message' => 'You can only delete your own messages.',
            ], 403);
        }

        $message->delete();

        event(new IndustryMessageDeleted($message->industry_conversation_id, $message->id));

        if ($conversation->last_message_id === $message->id) {
            $conversation->update(['last_message_id' => $conversation->messages()->max('id')]);
        }

        $conversation->loadMissing(['industry' => fn ($q) => $q->withTrashed()]);
        $receiverId = $isIndustryOwner ? (int) $conversation->user_id : (int) ($conversation->industry?->created_by ?? 0);
        $receiverScope = $isIndustryOwner ? 'user' : 'industry';
        $actorScope = $isIndustryOwner ? 'industry' : 'user';
        $recipientArchived = $isIndustryOwner
            ? $conversation->isArchivedForUser()
            : $conversation->isArchivedForIndustry();
        $recipientDeleted = $isIndustryOwner
            ? $conversation->isDeletedForUser()
            : $conversation->isDeletedForIndustry();

        if (! $recipientDeleted && $receiverId > 0) {
            if (! $recipientArchived) {
                $unreadCount = $isIndustryOwner ? $conversation->unreadCountForUser() : $conversation->unreadCountForIndustry();
                $unreadSummary = $isIndustryOwner
                    ? IndustryConversation::unreadSummaryForUser($conversation->user_id)
                    : IndustryConversation::unreadSummaryForIndustry($conversation->industry_id);

                event(new IndustryConversationUpdated(
                    $conversation,
                    $receiverId,
                    $unreadCount,
                    null,
                    $unreadSummary['unread_conversation_count'],
                    $unreadSummary['total_unread_messages'],
                    $receiverScope,
                ));
            } else {
                $unreadCount = $isIndustryOwner
                    ? $conversation->unreadCountForUser(true)
                    : $conversation->unreadCountForIndustry(true);

                event(new ArchivedIndustryConversationUpdated(
                    $conversation,
                    $receiverId,
                    $unreadCount,
                    null,
                    $receiverScope,
                ));
            }
        }

        $actorUnreadCount = $isIndustryOwner ? $conversation->unreadCountForIndustry() : $conversation->unreadCountForUser();
        $actorSummary = $isIndustryOwner
            ? IndustryConversation::unreadSummaryForIndustry($conversation->industry_id)
            : IndustryConversation::unreadSummaryForUser($conversation->user_id);

        event(new IndustryConversationUpdated(
            $conversation,
            $currentUser->id,
            $actorUnreadCount,
            null,
            $actorSummary['unread_conversation_count'],
            $actorSummary['total_unread_messages'],
            $actorScope,
        ));

        return response()->json([
            'success' => true,
            'message' => 'Message deleted successfully.',
        ]);
    }

    /**
     * React to an industry message.
     */
    public function react(Request $request, IndustryMessage $message): JsonResponse
    {
        $currentUser = $request->user();

        if (($error = $this->authorizeReactionTarget($message, $currentUser)) instanceof JsonResponse) {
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

        $reaction = IndustryMessageReaction::where('industry_message_id', $message->id)
            ->where('user_id', $currentUser->id)
            ->first();

        if ($reaction && $reaction->reaction === $validated['reaction']) {
            $reaction->delete();
            $changed = null;
        } else {
            try {
                IndustryMessageReaction::updateOrCreate(
                    ['industry_message_id' => $message->id, 'user_id' => $currentUser->id],
                    ['reaction' => $validated['reaction']]
                );
            } catch (UniqueConstraintViolationException) {
                IndustryMessageReaction::where('industry_message_id', $message->id)
                    ->where('user_id', $currentUser->id)
                    ->update(['reaction' => $validated['reaction']]);
            }
            $changed = $validated['reaction'];
        }

        $message->load('reactions.user');
        $reactions = $this->support->reactionSummary($message->reactions);

        event(new IndustryMessageReactionChanged($message->industry_conversation_id, $message->id, $reactions, $currentUser->id));

        return response()->json([
            'success' => true,
            'message' => $changed ? 'Reaction added.' : 'Reaction removed.',
            'my_reaction' => $changed,
            'reactions' => $reactions,
        ]);
    }

    /**
     * Unreact to an industry message.
     */
    public function unreact(Request $request, IndustryMessage $message): JsonResponse
    {
        $currentUser = $request->user();

        if (($error = $this->authorizeReactionTarget($message, $currentUser)) instanceof JsonResponse) {
            return $error;
        }

        IndustryMessageReaction::where('industry_message_id', $message->id)
            ->where('user_id', $currentUser->id)
            ->delete();

        $message->load('reactions.user');
        $reactions = $this->support->reactionSummary($message->reactions);

        event(new IndustryMessageReactionChanged($message->industry_conversation_id, $message->id, $reactions, $currentUser->id));

        return response()->json([
            'success' => true,
            'message' => 'Reaction removed.',
            'my_reaction' => null,
            'reactions' => $reactions,
        ]);
    }

    private function authorizeReactionTarget(IndustryMessage $message, User $currentUser): ?JsonResponse
    {
        $conversation = $message->conversation;

        if (($error = $this->authorizeConversation($conversation, $currentUser->id)) instanceof JsonResponse) {
            return $error;
        }

        $isIndustryOwner = $this->isIndustryOwner($currentUser, $conversation);
        $clearedId = $isIndustryOwner
            ? $conversation->industry_cleared_message_id
            : $conversation->user_cleared_message_id;

        if ($clearedId !== null && $message->id <= $clearedId) {
            return response()->json(['success' => false, 'message' => 'Message not found.'], 404);
        }

        $partnerUserId = $isIndustryOwner ? (int) $conversation->user_id : (int) ($conversation->industry?->created_by ?? 0);

        return $this->ensureNotBlocked($currentUser->id, $partnerUserId);
    }

    private function authorizeConversation(IndustryConversation $conversation, int $userId): ?JsonResponse
    {
        $conversation->loadMissing(['industry' => fn ($q) => $q->withTrashed()]);
        $isIndustryOwner = (int) $conversation->industry?->created_by === $userId;
        $isUser = (int) $conversation->user_id === $userId;

        if (! $isIndustryOwner && ! $isUser) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 403);
        }

        if ($isIndustryOwner && $conversation->isDeletedForIndustry()) {
            return response()->json(['success' => false, 'message' => 'Conversation not found.'], 404);
        }

        if ($isUser && $conversation->isDeletedForUser()) {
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

    private function isIndustryOwner($user, IndustryConversation $conversation): bool
    {
        return (int) $conversation->industry?->created_by === (int) $user->id;
    }

    private function replyPreview(?IndustryMessage $replyTo, ?int $viewerId = null, ?bool $viewerIsIndustryOwner = null): ?array
    {
        if (! $replyTo instanceof IndustryMessage) {
            return null;
        }

        $isMine = false;
        if ($viewerId !== null && $viewerIsIndustryOwner !== null) {
            $isMine = $viewerIsIndustryOwner
                ? $replyTo->sender_type === 'industry'
                : ($replyTo->sender_type === 'user' && (int) $replyTo->sender_id === $viewerId);
        }

        return [
            'id' => $replyTo->id,
            'sender_type' => $replyTo->sender_type,
            'sender_id' => $replyTo->sender_id,
            'is_mine' => $isMine,
            'type' => $replyTo->type,
            'message' => $replyTo->message,
            'file_url' => $replyTo->file_url,
            'file_name' => $replyTo->file_name,
            'file_category' => $replyTo->file_category,
        ];
    }
}
