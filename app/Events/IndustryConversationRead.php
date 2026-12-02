<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class IndustryConversationRead implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $conversationId,
        public string $readerType,
        public int $readerId,
        public ?int $lastReadMessageId,
        public string $readAt,
        public ?int $otherUserId = null,
    ) {}

    public function broadcastOn(): array
    {
        $channels = [
            new PrivateChannel('industry-conversation.'.$this->conversationId),
        ];

        if ($this->otherUserId && $this->otherUserId !== $this->readerId) {
            $channels[] = new PrivateChannel('App.Models.User.'.$this->otherUserId);
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'IndustryConversationRead';
    }

    public function broadcastWith(): array
    {
        return [
            'conversation_id' => $this->conversationId,
            'reader_type' => $this->readerType,
            'reader_id' => $this->readerId,
            'last_read_message_id' => $this->lastReadMessageId,
            'read_at' => $this->readAt,
        ];
    }
}
