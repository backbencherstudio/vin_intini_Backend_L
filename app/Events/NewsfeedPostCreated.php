<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Industry;
use App\Models\Post;
use App\Models\User;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class NewsfeedPostCreated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  array<int, Channel>  $channels
     */
    public function __construct(
        public int $postId,
        public int $authorId,
        public string $authorName,
        public ?string $authorAvatarUrl,
        public string $visibility,
        public ?int $groupId = null,
        public ?int $industryId = null,
        public array $channels = [],
        public ?string $createdAt = null,
    ) {}

    public static function fromPost(
        Post $post,
        User $author,
        array $channels,
        ?Industry $industry = null,
        ?int $groupId = null,
    ): self {
        $isIndustryPost = $industry instanceof Industry;
        $displayName = $isIndustryPost
            ? ($industry->name ?: trim(($author->first_name ?? '').' '.($author->last_name ?? '')))
            : trim(($author->first_name ?? '').' '.($author->last_name ?? ''));

        $avatarUrl = $isIndustryPost
            ? ($industry->logo ?? $author->profile_image_url)
            : $author->profile_image_url;

        return new self(
            postId: (int) $post->id,
            authorId: (int) $author->id,
            authorName: $displayName !== '' ? $displayName : 'Mind Unite Member',
            authorAvatarUrl: $avatarUrl,
            visibility: (string) $post->visibility,
            groupId: $groupId,
            industryId: $industry?->id,
            channels: $channels,
            createdAt: $post->created_at?->toIso8601String(),
        );
    }

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return $this->channels;
    }

    public function broadcastAs(): string
    {
        return 'NewsfeedPostCreated';
    }

    public function broadcastWith(): array
    {
        return [
            'post_id' => $this->postId,
            'author_id' => $this->authorId,
            'author_name' => $this->authorName,
            'author_profile_image_url' => $this->authorAvatarUrl,
            'visibility' => $this->visibility,
            'group_id' => $this->groupId,
            'industry_id' => $this->industryId,
            'created_at' => $this->createdAt,
        ];
    }
}
