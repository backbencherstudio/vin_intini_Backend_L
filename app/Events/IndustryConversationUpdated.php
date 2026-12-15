<?php

namespace App\Events;

use App\Models\IndustryConversation;
use App\Models\IndustryMessage;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class IndustryConversationUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public IndustryConversation $conversation,
        public int $receiverId,
        public int $unreadCount,
        public ?IndustryMessage $message = null,
        public int $unreadConversationCount = 0,
        public int $totalUnreadMessages = 0,
        public ?string $scope = null,
    ) {}

    public function broadcastOn(): array
    {
        $channels = [new PrivateChannel('App.Models.User.'.$this->receiverId)];

        if ($this->resolveScope() === 'industry') {
            $channels[] = new PrivateChannel('industry.'.$this->conversation->industry_id);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'IndustryConversationUpdated';
    }

    public function broadcastWith(): array
    {
        $resolvedScope = $this->resolveScope();

        $payload = [
            'conversation_id' => $this->conversation->id,
            'industry_id' => $this->conversation->industry_id,
            'scope' => $resolvedScope,
            'unread_count' => $this->unreadCount,
            'unread_conversation_count' => $this->unreadConversationCount,
            'total_unread_messages' => $this->totalUnreadMessages,
            'industry' => null,
            'user' => null,
            'last_message' => null,
        ];

        if ($this->message instanceof IndustryMessage) {
            $this->conversation->loadMissing([
                'industry' => fn ($q) => $q->withTrashed(),
                'user' => fn ($q) => $q->withTrashed(),
            ]);
            $industry = $this->conversation->industry;
            $otherUser = $this->conversation->user;

            $payload['industry'] = $industry ? [
                'id' => $industry->id,
                'name' => $industry->name,
                'logo' => $industry->logo,
                'has_verified_badge' => (bool) $industry?->has_verified_badge,
            ] : null;
            $payload['user'] = $otherUser ? [
                'id' => $otherUser->id,
                'name' => trim(($otherUser->first_name ?? '').' '.($otherUser->last_name ?? '')),
                'profile_image_url' => $otherUser->profile_image_url,
                'has_verified_badge' => (bool) $otherUser?->has_verified_badge,
            ] : null;
            $payload['last_message'] = [
                'id' => $this->message->id,
                'type' => $this->message->display_type,
                'message' => $this->message->message,
                'file_url' => $this->message->file_url,
                'file_name' => $this->message->file_name,
                'sender_type' => $this->message->sender_type,
                'sender_id' => $this->message->sender_id,
                'created_at' => $this->message->created_at?->toISOString(),
            ];
        }

        return $payload;
    }

    private function resolveScope(): ?string
    {
        if ($this->scope !== null) {
            return $this->scope;
        }

        if ($this->message instanceof IndustryMessage) {
            return $this->message->sender_type === 'user' ? 'industry' : 'user';
        }

        return null;
    }
}
