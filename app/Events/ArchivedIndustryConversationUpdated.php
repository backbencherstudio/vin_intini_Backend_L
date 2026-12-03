<?php

namespace App\Events;

use App\Models\IndustryConversation;
use App\Models\IndustryMessage;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ArchivedIndustryConversationUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public IndustryConversation $conversation,
        public int $receiverId,
        public int $unreadCount,
        public ?IndustryMessage $message = null,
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
        return 'ArchivedIndustryConversationUpdated';
    }

    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversation->id,
            'industry_id' => $this->conversation->industry_id,
            'scope' => $this->resolveScope(),
            'unread_count' => $this->unreadCount,
            'last_message' => $this->message instanceof IndustryMessage ? [
                'id' => $this->message->id,
                'type' => $this->message->display_type,
                'message' => $this->message->message,
                'file_url' => $this->message->file_url,
                'file_name' => $this->message->file_name,
                'sender_type' => $this->message->sender_type,
                'sender_id' => $this->message->sender_id,
                'created_at' => $this->message->created_at->toISOString(),
            ] : null,
        ];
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
