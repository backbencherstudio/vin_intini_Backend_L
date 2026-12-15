<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class UserBlockUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public int $recipientUserId,
        public int $otherUserId,
        public bool $isBlocked,
        public bool $blockedByMe,
    ) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('App.Models.User.'.$this->recipientUserId),
        ];
    }

    public function broadcastAs(): string
    {
        return 'UserBlockUpdated';
    }

    public function broadcastWith(): array
    {
        return [
            'other_user_id' => $this->otherUserId,
            'is_blocked' => $this->isBlocked,
            'blocked_by_me' => $this->blockedByMe,
        ];
    }
}
