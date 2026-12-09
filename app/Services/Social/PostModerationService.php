<?php

declare(strict_types=1);

namespace App\Services\Social;

use App\Models\Comment;
use App\Models\Post;
use App\Models\PostLike;
use App\Models\Reply;
use App\Models\Scopes\VisiblePostScope;
use App\Models\User;
use App\Models\UserReport;
use App\Notifications\CommentModeratedNotification;
use App\Notifications\PostModeratedNotification;
use App\Services\Security\SecurityAuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Admin-side moderation of newsfeed posts (user, group, and company posts).
 *
 * Hiding is a reversible takedown: the post disappears from every platform
 * surface through {@see VisiblePostScope} but its data is
 * kept for appeals. Deleting is permanent and removes media, comments, and likes.
 */
class PostModerationService
{
    public function __construct(
        protected SecurityAuditService $auditService,
    ) {}

    /**
     * Hide a post from the platform and resolve any open reports against it.
     */
    public function hide(Post $post, User $admin, string $reason, bool $notifyAuthor = true): Post
    {
        if ($post->isHidden()) {
            return $post;
        }

        DB::transaction(function () use ($post, $admin, $reason): void {
            $post->forceFill([
                'hidden_at' => now(),
                'hidden_by' => $admin->id,
                'hidden_reason' => $reason,
            ])->save();

            $this->resolveOpenReports($post->id, $admin, $reason);
        });

        $this->audit($admin, 'admin.post.hidden', $post, ['reason' => $reason]);

        if ($notifyAuthor) {
            $this->notifyAuthor($post->user_id, $post->id, PostModeratedNotification::ACTION_HIDDEN, PostModeratedNotification::snapshotFor($post), $reason);
        }

        return $post;
    }

    /**
     * Make a previously hidden post visible again.
     */
    public function restore(Post $post, User $admin, bool $notifyAuthor = true): Post
    {
        if (! $post->isHidden()) {
            return $post;
        }

        $post->forceFill([
            'hidden_at' => null,
            'hidden_by' => null,
            'hidden_reason' => null,
        ])->save();

        $this->audit($admin, 'admin.post.restored', $post);

        if ($notifyAuthor) {
            $this->notifyAuthor($post->user_id, $post->id, PostModeratedNotification::ACTION_RESTORED, PostModeratedNotification::snapshotFor($post));
        }

        return $post;
    }

    /**
     * Permanently delete a post together with its media, comments, replies, and likes.
     */
    public function delete(Post $post, User $admin, ?string $reason = null, bool $notifyAuthor = true): void
    {
        $postId = (int) $post->id;
        $authorId = $post->user_id ? (int) $post->user_id : null;
        $postType = $post->postType();
        // Captured before deletion; the media files are removed with the post, so no thumbnail.
        $snapshot = PostModeratedNotification::snapshotFor($post, includeThumbnail: false);

        DB::transaction(function () use ($post, $admin, $reason): void {
            $this->resolveOpenReports($post->id, $admin, $reason);

            PostLike::where('post_id', $post->id)->delete();
            $post->groups()->detach();
            $post->delete();
        });

        $this->auditService->log($admin, 'admin.post.deleted', [
            'post_id' => $postId,
            'post_type' => $postType,
            'author_id' => $authorId,
            'reason' => $reason,
        ], 'warning');

        if ($notifyAuthor) {
            $this->notifyAuthor($authorId, $postId, PostModeratedNotification::ACTION_DELETED, $snapshot, $reason);
        }
    }

    /**
     * Apply one moderation action to many posts at once.
     *
     * @param  list<int>  $postIds
     * @return array{processed: int, skipped: int}
     */
    public function bulk(string $action, array $postIds, User $admin, ?string $reason, bool $notifyAuthor = true): array
    {
        $posts = Post::withModerated()->with('industryLink', 'groups')->whereIn('id', $postIds)->get();
        $processed = 0;

        foreach ($posts as $post) {
            $wasHidden = $post->isHidden();

            match ($action) {
                'hide' => $this->hide($post, $admin, (string) $reason, $notifyAuthor),
                'restore' => $this->restore($post, $admin, $notifyAuthor),
                'delete' => $this->delete($post, $admin, $reason, $notifyAuthor),
            };

            $changed = match ($action) {
                'hide' => ! $wasHidden,
                'restore' => $wasHidden,
                default => true,
            };

            if ($changed) {
                $processed++;
            }
        }

        return [
            'processed' => $processed,
            'skipped' => count(array_unique($postIds)) - $processed,
        ];
    }

    /**
     * Delete a comment and all of its replies, keeping the post counter in sync.
     */
    public function deleteComment(Comment $comment, User $admin, ?string $reason = null, bool $notifyAuthor = true): void
    {
        $post = Post::withModerated()->with('industryLink')->find($comment->post_id);

        DB::transaction(function () use ($comment, $post): void {
            $replyCount = $comment->replies()->count();
            $comment->delete();

            if ($post instanceof Post) {
                // Company posts count replies in `total_comment`; personal and group posts count only top-level comments.
                $decrease = 1 + ($post->isCompanyPost() ? $replyCount : 0);
                $this->decrementCommentTotal($post, $decrease);
            }
        });

        $this->auditService->log($admin, 'admin.post.comment_deleted', [
            'comment_id' => $comment->id,
            'post_id' => $comment->post_id,
            'author_id' => $comment->user_id,
            'reason' => $reason,
        ], 'warning');

        if ($notifyAuthor) {
            $this->notifyCommentAuthor($comment->user_id, 'comment', $comment->comment, $post, $admin, $reason);
        }
    }

    /**
     * Delete a single reply, keeping comment and post counters in sync.
     */
    public function deleteReply(Reply $reply, User $admin, ?string $reason = null, bool $notifyAuthor = true): void
    {
        $comment = $reply->comment;
        $post = Post::withModerated()->with('industryLink')->find($reply->post_id ?? $comment?->post_id);

        DB::transaction(function () use ($reply, $comment, $post): void {
            $reply->delete();

            if ($comment instanceof Comment && $comment->reply_count > 0) {
                $comment->decrement('reply_count');
            }

            if ($post instanceof Post && $post->isCompanyPost()) {
                $this->decrementCommentTotal($post, 1);
            }
        });

        $this->auditService->log($admin, 'admin.post.reply_deleted', [
            'reply_id' => $reply->id,
            'comment_id' => $reply->comment_id,
            'post_id' => $post?->id,
            'author_id' => $reply->user_id,
            'reason' => $reason,
        ], 'warning');

        if ($notifyAuthor) {
            $this->notifyCommentAuthor($reply->user_id, 'reply', $reply->reply, $post, $admin, $reason);
        }
    }

    /**
     * Tell the writer of a removed comment or reply, unless the admin removed their own.
     */
    private function notifyCommentAuthor(?int $authorId, string $kind, ?string $body, ?Post $post, User $admin, ?string $reason): void
    {
        if ($authorId === null || $authorId === (int) $admin->id) {
            return;
        }

        $author = User::find($authorId);
        if (! $author instanceof User) {
            return;
        }

        try {
            $author->notify(new CommentModeratedNotification(
                $kind,
                $body,
                $post?->id,
                $post instanceof Post && ! $post->isHidden(),
                $reason !== null && trim($reason) !== '' ? trim($reason) : null,
            ));
        } catch (\Throwable $e) {
            Log::warning('Failed to notify comment author about moderation action.', [
                'post_id' => $post?->id,
                'kind' => $kind,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Close every pending or reviewed report on the post as resolved by content removal.
     */
    private function resolveOpenReports(int $postId, User $admin, ?string $note): void
    {
        $note = $note !== null && trim($note) !== '' ? trim($note) : 'Resolved from Post Management.';

        $openReports = UserReport::query()
            ->where('reportable_type', UserReport::TYPE_POST)
            ->where('reportable_id', $postId)
            ->whereIn('status', [UserReport::STATUS_PENDING, UserReport::STATUS_REVIEWED]);

        (clone $openReports)->whereNull('admin_note')->update(['admin_note' => $note]);

        $openReports->update([
            'status' => UserReport::STATUS_RESOLVED,
            'moderation_action' => UserReport::ACTION_REMOVE_CONTENT,
            'reviewed_by' => $admin->id,
            'reviewed_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function decrementCommentTotal(Post $post, int $by): void
    {
        $current = (int) Post::withModerated()->whereKey($post->id)->lockForUpdate()->value('total_comment');

        Post::withModerated()
            ->whereKey($post->id)
            ->update(['total_comment' => max(0, $current - max(0, $by))]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function audit(User $admin, string $event, Post $post, array $extra = []): void
    {
        $this->auditService->log($admin, $event, [
            'post_id' => $post->id,
            'post_type' => $post->postType(),
            'author_id' => $post->user_id,
            ...$extra,
        ]);
    }

    /**
     * @param  array<string, mixed>  $snapshot  Output of {@see PostModeratedNotification::snapshotFor()}.
     */
    /**
     * Change a post's audience or comment permissions. Admins never edit the
     * author's words; content problems are handled by hiding or deleting.
     *
     * @param  array{visibility?: string, who_can_comment?: string}  $settings
     * @return array<string, array{from: mixed, to: mixed}> The settings that actually changed.
     */
    public function updateSettings(Post $post, User $admin, array $settings, ?string $reason = null, bool $notifyAuthor = true): array
    {
        $changes = [];
        foreach ($settings as $field => $value) {
            if ($post->{$field} !== $value) {
                $changes[$field] = ['from' => $post->{$field}, 'to' => $value];
            }
        }

        if ($changes === []) {
            return [];
        }

        $post->fill(array_map(fn (array $change): mixed => $change['to'], $changes))->save();

        $this->audit($admin, 'admin.post.settings_updated', $post, [
            'changes' => $changes,
            'reason' => $reason,
        ]);

        if ($notifyAuthor) {
            $this->notifyAuthor(
                $post->user_id,
                $post->id,
                PostModeratedNotification::ACTION_SETTINGS_CHANGED,
                PostModeratedNotification::snapshotFor($post),
                $reason,
                $changes,
            );
        }

        return $changes;
    }

    /**
     * @param  array<string, array{from: mixed, to: mixed}>  $changes
     */
    private function notifyAuthor(?int $authorId, int $postId, string $action, array $snapshot, ?string $reason = null, array $changes = []): void
    {
        if ($authorId === null) {
            return;
        }

        $author = User::find($authorId);
        if (! $author instanceof User) {
            return;
        }

        try {
            $author->notify(new PostModeratedNotification($postId, $action, $snapshot, $reason, $changes));
        } catch (\Throwable $e) {
            // A broadcast or push outage must never roll back a completed moderation action.
            Log::warning('Failed to notify post author about moderation action.', [
                'post_id' => $postId,
                'action' => $action,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
