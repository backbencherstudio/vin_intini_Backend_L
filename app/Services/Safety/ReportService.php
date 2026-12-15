<?php

declare(strict_types=1);

namespace App\Services\Safety;

use App\Enums\IndustryJobPostStatus;
use App\Events\IndustryMessageDeleted;
use App\Events\MessageDeleted;
use App\Events\UserBlockUpdated;
use App\Models\Comment;
use App\Models\Connection;
use App\Models\Conversation;
use App\Models\Group;
use App\Models\GroupUser;
use App\Models\Industry;
use App\Models\IndustryConversation;
use App\Models\IndustryJobPost;
use App\Models\IndustryMessage;
use App\Models\IndustryProduct;
use App\Models\Message;
use App\Models\Post;
use App\Models\Publication;
use App\Models\Reply;
use App\Models\User;
use App\Models\UserBlock;
use App\Models\UserReport;
use App\Notifications\ContentModeratedNotification;
use App\Notifications\JobRejectedNotification;
use App\Services\Industry\IndustryProductService;
use App\Services\Messaging\MessageSupportService;
use App\Services\Social\PostModerationService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ReportService
{
    /** Job states members can see; drafts, pending, rejected and archived jobs are private. */
    private const PUBLIC_JOB_STATUSES = ['published', 'paused', 'closed', 'expired'];

    public function __construct(
        protected MessageSupportService $support,
        protected IndustryProductService $productService,
        protected PostModerationService $postModeration,
        protected AccountModerationService $accountModeration,
        protected GroupModerationService $groupModeration,
        protected AdminModerationAlertService $adminAlerts,
    ) {}

    /**
     * Validate target access, create a polymorphic safety report, and optionally block the owner.
     *
     * @param  array<string, mixed>  $payload
     * @return array{report: UserReport, blocked: bool}
     */
    public function submitReport(
        User $reporter,
        string $type,
        int|string $identifier,
        array $payload,
    ): array {
        $type = strtolower(trim($type));
        $label = UserReport::REPORTABLE_LABELS[$type] ?? ucfirst($type);

        $target = $this->resolveTarget($type, $identifier, withTrashed: false);
        // Items the reporter cannot see are treated as missing, so IDs can't be probed.
        if (! $target instanceof Model || ! $this->reporterCanSee($reporter, $target)) {
            $this->abortJson(404, "The reported {$label} could not be found.");
        }

        $ownerId = $this->extractOwnerId($type, $target);
        $resolvedId = (int) $target->getKey();
        $conversationId = isset($payload['conversation_id']) ? (int) $payload['conversation_id'] : null;
        $industryConversationId = isset($payload['industry_conversation_id'])
            ? (int) $payload['industry_conversation_id']
            : null;

        if ($type === UserReport::TYPE_MESSAGE && $target instanceof Message) {
            $conversation = $target->conversation;
            $isParticipant = $conversation instanceof Conversation
                && ((int) $conversation->user_id_1 === (int) $reporter->id
                    || (int) $conversation->user_id_2 === (int) $reporter->id);

            if (! $isParticipant) {
                $this->abortJson(403, 'You are not authorized to report this message.');
            }

            if ((int) $target->sender_id === (int) $reporter->id) {
                $this->abortJson(422, 'You cannot report your own message.');
            }

            $conversationId = (int) $target->conversation_id;
            $industryConversationId = null;
        } elseif ($type === UserReport::TYPE_INDUSTRY_MESSAGE && $target instanceof IndustryMessage) {
            $conversation = $target->conversation;
            $industryOwnerId = (int) ($conversation?->industry?->created_by ?? 0);
            $isParticipant = $conversation instanceof IndustryConversation
                && ((int) $conversation->user_id === (int) $reporter->id
                    || $industryOwnerId === (int) $reporter->id);

            if (! $isParticipant) {
                $this->abortJson(403, 'You are not authorized to report this company message.');
            }

            $sentByReporter = $target->sender_type === 'industry'
                ? $industryOwnerId === (int) $reporter->id
                : (int) $target->sender_id === (int) $reporter->id;

            if ($sentByReporter) {
                $this->abortJson(422, 'You cannot report your own message.');
            }

            $industryConversationId = (int) $target->industry_conversation_id;
            $conversationId = null;
        } elseif ($ownerId !== null && $ownerId === (int) $reporter->id) {
            $selfLabel = strtolower($label);
            $this->abortJson(422, "You cannot report your own {$selfLabel}.");
        }

        $details = isset($payload['details']) ? trim((string) $payload['details']) : '';

        // Locking the reporter's row serialises their submissions, so a double
        // click cannot slip two reports past the duplicate check.
        $report = DB::transaction(function () use ($reporter, $type, $resolvedId, $ownerId, $conversationId, $industryConversationId, $payload, $details): UserReport {
            User::query()->whereKey($reporter->id)->lockForUpdate()->first();

            $duplicateExists = UserReport::query()
                ->where('reporter_id', $reporter->id)
                ->where('reportable_type', $type)
                ->where('reportable_id', $resolvedId)
                ->whereIn('status', UserReport::OPEN_STATUSES)
                ->exists();

            if ($duplicateExists) {
                $this->abortJson(
                    422,
                    'You already have an active report for this item. Our Trust & Safety team is reviewing it.'
                );
            }

            $recentlyDecided = UserReport::query()
                ->where('reporter_id', $reporter->id)
                ->where('reportable_type', $type)
                ->where('reportable_id', $resolvedId)
                ->whereNotIn('status', UserReport::OPEN_STATUSES)
                ->where('reviewed_at', '>=', now()->subDays(UserReport::REPORT_AGAIN_COOLDOWN_DAYS))
                ->exists();

            if ($recentlyDecided) {
                $this->abortJson(
                    422,
                    'You reported this recently and our team has already reviewed it. You can see the outcome in My reports.'
                );
            }

            return UserReport::create([
                'reporter_id' => $reporter->id,
                'reported_user_id' => $ownerId,
                'reportable_type' => $type,
                'reportable_id' => $resolvedId,
                'conversation_id' => $conversationId ?: null,
                'industry_conversation_id' => $industryConversationId ?: null,
                'reason' => (string) $payload['reason'],
                'details' => $details !== '' ? $details : null,
                'status' => UserReport::STATUS_PENDING,
            ]);
        });

        $this->adminAlerts->reportSubmitted($report);

        $blocked = false;
        if (! empty($payload['also_block']) && $ownerId !== null && $ownerId !== (int) $reporter->id) {
            UserBlock::firstOrCreate([
                'blocker_id' => $reporter->id,
                'blocked_id' => $ownerId,
            ]);
            $this->broadcastBlockStatus((int) $reporter->id, $ownerId);
            $blocked = true;
        }

        return [
            'report' => $report,
            'blocked' => $blocked,
        ];
    }

    /**
     * Broadcast updated block state to both users using privacy-safe payloads.
     */
    public function broadcastBlockStatus(int $actorId, int $targetId): void
    {
        $isBlockedBetween = $this->support->isBlockedBetween($actorId, $targetId);
        $actorBlockedTarget = UserBlock::where('blocker_id', $actorId)->where('blocked_id', $targetId)->exists();
        $targetBlockedActor = UserBlock::where('blocker_id', $targetId)->where('blocked_id', $actorId)->exists();

        event(new UserBlockUpdated($actorId, $targetId, $isBlockedBetween, $actorBlockedTarget));
        event(new UserBlockUpdated($targetId, $actorId, $isBlockedBetween, $targetBlockedActor));
    }

    /**
     * Resolve a reportable target model by canonical type and numeric or public string ID.
     */
    public function resolveTarget(string $type, int|string $identifier, bool $withTrashed = false): ?Model
    {
        $isNumeric = is_int($identifier) || (is_string($identifier) && ctype_digit($identifier));
        $numericId = $isNumeric ? (int) $identifier : null;
        $strId = trim((string) $identifier);

        return match ($type) {
            UserReport::TYPE_USER => $numericId !== null
                ? ($withTrashed ? User::withTrashed()->find($numericId) : User::find($numericId))
                : User::where('username', $strId)->first(),

            UserReport::TYPE_POST => $numericId !== null
                ? ($withTrashed ? Post::withModerated() : Post::query())
                    ->with(['user' => fn ($q) => $q->withTrashed(), 'media'])
                    ->find($numericId)
                : null,

            UserReport::TYPE_JOB => $numericId !== null
                ? IndustryJobPost::with(['industry' => fn ($q) => $q->withTrashed(), 'creator' => fn ($q) => $q->withTrashed()])->find($numericId)
                : null,

            UserReport::TYPE_PRODUCT => (function () use ($numericId, $strId, $withTrashed): ?IndustryProduct {
                $query = IndustryProduct::query();
                if ($withTrashed) {
                    $query->withTrashed();
                }

                return $query
                    ->with(['industry' => fn ($q) => $q->withTrashed(), 'creator' => fn ($q) => $q->withTrashed()])
                    ->where(function ($q) use ($numericId, $strId): void {
                        if ($numericId !== null) {
                            $q->where('id', $numericId)->orWhere('product_id', $strId);
                        } else {
                            $q->where('product_id', $strId);
                        }
                    })
                    ->first();
            })(),

            UserReport::TYPE_PUBLICATION => (function () use ($numericId, $strId, $withTrashed): ?Publication {
                $query = Publication::query();
                if ($withTrashed) {
                    $query->withTrashed();
                }

                return $query
                    ->with(['industry' => fn ($q) => $q->withTrashed(), 'creator' => fn ($q) => $q->withTrashed()])
                    ->where(function ($q) use ($numericId, $strId): void {
                        if ($numericId !== null) {
                            $q->where('id', $numericId)->orWhere('publication_id', $strId);
                        } else {
                            $q->where('publication_id', $strId);
                        }
                    })
                    ->first();
            })(),

            UserReport::TYPE_INDUSTRY => (function () use ($numericId, $strId, $withTrashed): ?Industry {
                $query = Industry::query();
                if ($withTrashed) {
                    $query->withTrashed();
                }

                return $query
                    ->with(['creator' => fn ($q) => $q->withTrashed()])
                    ->where(function ($q) use ($numericId, $strId): void {
                        if ($numericId !== null) {
                            $q->where('id', $numericId);
                        } else {
                            $q->where('slug', $strId);
                        }
                    })
                    ->first();
            })(),

            UserReport::TYPE_MESSAGE => $numericId !== null
                ? ($withTrashed
                    ? Message::withTrashed()->with(['conversation', 'sender' => fn ($q) => $q->withTrashed()])->find($numericId)
                    : Message::with(['conversation', 'sender'])->find($numericId))
                : null,

            UserReport::TYPE_INDUSTRY_MESSAGE => $numericId !== null
                ? ($withTrashed
                    ? IndustryMessage::withTrashed()->with(['conversation.industry' => fn ($q) => $q->withTrashed(), 'sender' => fn ($q) => $q->withTrashed()])->find($numericId)
                    : IndustryMessage::with(['conversation.industry', 'sender'])->find($numericId))
                : null,

            UserReport::TYPE_COMMENT => $numericId !== null
                ? Comment::with(['user' => fn ($q) => $q->withTrashed()])->find($numericId)
                : null,

            UserReport::TYPE_REPLY => $numericId !== null
                ? Reply::with(['user' => fn ($q) => $q->withTrashed(), 'comment'])->find($numericId)
                : null,

            UserReport::TYPE_GROUP => Group::with(['creator' => fn ($q) => $q->withTrashed()])
                ->byIdentifier($isNumeric ? (int) $numericId : $strId)
                ->first(),

            default => null,
        };
    }

    /**
     * Whether the reporter can actually see the item, using the same rules
     * as the feed and listing pages.
     */
    private function reporterCanSee(User $reporter, Model $target): bool
    {
        return match (true) {
            $target instanceof Post => $this->canSeePost($reporter, $target),
            $target instanceof Comment => $this->canSeePostId($reporter, (int) $target->post_id),
            $target instanceof Reply => $this->canSeePostId($reporter, (int) ($target->post_id ?? $target->comment?->post_id)),
            $target instanceof IndustryJobPost => (int) $target->created_by === (int) $reporter->id
                || in_array($this->enumValue($target->status), self::PUBLIC_JOB_STATUSES, true),
            $target instanceof IndustryProduct => (int) $target->creator_id === (int) $reporter->id
                || $target->status === 'active',
            $target instanceof Publication => (int) $target->creator_id === (int) $reporter->id
                || in_array($target->status, Publication::LIVE_STATUSES, true),
            $target instanceof Industry => (int) $target->created_by === (int) $reporter->id
                || $target->status !== 'paused',
            $target instanceof Group => $this->canSeeGroup($reporter, $target),
            // Users and messages: existence and participation are checked elsewhere.
            default => true,
        };
    }

    /**
     * Same rule as the group page: suspended groups are gone, private groups
     * are members-only, and banned members no longer see the group.
     */
    private function canSeeGroup(User $reporter, Group $group): bool
    {
        if ((int) $group->creator_id === (int) $reporter->id) {
            return true;
        }

        if (! $group->isAvailableTo($reporter)) {
            return false;
        }

        $membershipStatus = GroupUser::where('group_id', $group->id)
            ->where('user_id', $reporter->id)
            ->value('status');

        if ($membershipStatus === 'banned') {
            return false;
        }

        return $group->type === 'public' || $membershipStatus !== null;
    }

    private function canSeePostId(User $reporter, int $postId): bool
    {
        $post = $postId > 0 ? Post::with('industryLink')->find($postId) : null;

        return $post instanceof Post && $this->canSeePost($reporter, $post);
    }

    private function canSeePost(User $reporter, Post $post): bool
    {
        if ((int) $post->user_id === (int) $reporter->id) {
            return true;
        }

        if ($post->isCompanyPost()) {
            return $post->isVisibleTo($reporter);
        }

        return match ($post->visibility) {
            'public' => true,
            'connections' => Connection::accepted()
                ->where(function ($q) use ($reporter, $post): void {
                    $q->where(fn ($q2) => $q2->where('sender_id', $reporter->id)->where('receiver_id', $post->user_id))
                        ->orWhere(fn ($q2) => $q2->where('sender_id', $post->user_id)->where('receiver_id', $reporter->id));
                })
                ->exists(),
            'groups' => $post->groups()
                ->whereHas('users', fn ($q) => $q->where('group_users.user_id', $reporter->id)->where('group_users.status', '!=', 'banned'))
                ->exists(),
            default => false,
        };
    }

    private function enumValue(mixed $value): string
    {
        return $value instanceof \BackedEnum ? (string) $value->value : (string) $value;
    }

    /**
     * Batch-load target preview summaries for a collection of reports without N+1 queries.
     *
     * @param  Collection<int, UserReport>  $reports
     * @return array<int, array<string, mixed>>
     */
    public function buildTargetPreviewsForCollection(Collection $reports): array
    {
        $groupedIds = [];
        foreach ($reports as $report) {
            $type = $report->reportable_type ?: UserReport::TYPE_USER;
            $targetId = $report->reportable_id ?? $report->reported_user_id;
            if ($targetId) {
                $groupedIds[$type][] = (int) $targetId;
            }
        }

        $loaded = [];

        if (! empty($groupedIds[UserReport::TYPE_USER])) {
            $loaded[UserReport::TYPE_USER] = User::withTrashed()
                ->whereIn('id', array_unique($groupedIds[UserReport::TYPE_USER]))
                ->get()
                ->keyBy('id');
        }

        if (! empty($groupedIds[UserReport::TYPE_POST])) {
            $loaded[UserReport::TYPE_POST] = Post::withModerated()
                ->with(['user' => fn ($q) => $q->withTrashed(), 'media'])
                ->whereIn('id', array_unique($groupedIds[UserReport::TYPE_POST]))
                ->get()
                ->keyBy('id');
        }

        if (! empty($groupedIds[UserReport::TYPE_JOB])) {
            $loaded[UserReport::TYPE_JOB] = IndustryJobPost::with(['industry' => fn ($q) => $q->withTrashed()])
                ->whereIn('id', array_unique($groupedIds[UserReport::TYPE_JOB]))
                ->get()
                ->keyBy('id');
        }

        if (! empty($groupedIds[UserReport::TYPE_PRODUCT])) {
            $loaded[UserReport::TYPE_PRODUCT] = IndustryProduct::withTrashed()
                ->with(['industry' => fn ($q) => $q->withTrashed()])
                ->whereIn('id', array_unique($groupedIds[UserReport::TYPE_PRODUCT]))
                ->get()
                ->keyBy('id');
        }

        if (! empty($groupedIds[UserReport::TYPE_PUBLICATION])) {
            $loaded[UserReport::TYPE_PUBLICATION] = Publication::withTrashed()
                ->with(['industry' => fn ($q) => $q->withTrashed()])
                ->whereIn('id', array_unique($groupedIds[UserReport::TYPE_PUBLICATION]))
                ->get()
                ->keyBy('id');
        }

        if (! empty($groupedIds[UserReport::TYPE_INDUSTRY])) {
            $loaded[UserReport::TYPE_INDUSTRY] = Industry::withTrashed()
                ->with(['creator' => fn ($q) => $q->withTrashed()])
                ->whereIn('id', array_unique($groupedIds[UserReport::TYPE_INDUSTRY]))
                ->get()
                ->keyBy('id');
        }

        if (! empty($groupedIds[UserReport::TYPE_MESSAGE])) {
            $loaded[UserReport::TYPE_MESSAGE] = Message::withTrashed()
                ->with(['sender' => fn ($q) => $q->withTrashed()])
                ->whereIn('id', array_unique($groupedIds[UserReport::TYPE_MESSAGE]))
                ->get()
                ->keyBy('id');
        }

        if (! empty($groupedIds[UserReport::TYPE_INDUSTRY_MESSAGE])) {
            $loaded[UserReport::TYPE_INDUSTRY_MESSAGE] = IndustryMessage::withTrashed()
                ->with(['conversation.industry' => fn ($q) => $q->withTrashed(), 'sender' => fn ($q) => $q->withTrashed()])
                ->whereIn('id', array_unique($groupedIds[UserReport::TYPE_INDUSTRY_MESSAGE]))
                ->get()
                ->keyBy('id');
        }

        if (! empty($groupedIds[UserReport::TYPE_COMMENT])) {
            $loaded[UserReport::TYPE_COMMENT] = Comment::with(['user' => fn ($q) => $q->withTrashed()])
                ->whereIn('id', array_unique($groupedIds[UserReport::TYPE_COMMENT]))
                ->get()
                ->keyBy('id');
        }

        if (! empty($groupedIds[UserReport::TYPE_REPLY])) {
            $loaded[UserReport::TYPE_REPLY] = Reply::with(['user' => fn ($q) => $q->withTrashed(), 'comment'])
                ->whereIn('id', array_unique($groupedIds[UserReport::TYPE_REPLY]))
                ->get()
                ->keyBy('id');
        }

        if (! empty($groupedIds[UserReport::TYPE_GROUP])) {
            $loaded[UserReport::TYPE_GROUP] = Group::with(['creator' => fn ($q) => $q->withTrashed()])
                ->withCount(['members' => fn ($q) => $q->where('group_users.status', 'active')])
                ->whereIn('id', array_unique($groupedIds[UserReport::TYPE_GROUP]))
                ->get()
                ->keyBy('id');
        }

        $previews = [];
        foreach ($reports as $report) {
            $type = $report->reportable_type ?: UserReport::TYPE_USER;
            $targetId = (int) ($report->reportable_id ?? $report->reported_user_id ?? 0);
            $model = $targetId > 0 ? ($loaded[$type][$targetId] ?? null) : null;
            $previews[$report->id] = $this->formatTargetPreview($type, $targetId, $model, $report);
        }

        return $previews;
    }

    /**
     * Format a normalized moderation preview card for any reportable target.
     *
     * @return array<string, mixed>
     */
    public function formatTargetPreview(string $type, int $targetId, ?Model $model, UserReport $report): array
    {
        if (! $model instanceof Model) {
            return [
                'type' => $type,
                'type_label' => UserReport::REPORTABLE_LABELS[$type] ?? ucfirst($type),
                'id' => $targetId ?: null,
                'exists' => false,
                'is_removed' => true,
                'title' => (UserReport::REPORTABLE_LABELS[$type] ?? 'Content').' (Removed / Unavailable)',
                'subtitle' => $targetId > 0 ? "ID #{$targetId}" : null,
                'excerpt' => 'This item is no longer present or has been permanently removed.',
                'image_url' => null,
                'status' => 'removed',
                'public_url' => null,
            ];
        }

        return match (true) {
            $type === UserReport::TYPE_USER && $model instanceof User => [
                'type' => UserReport::TYPE_USER,
                'type_label' => UserReport::REPORTABLE_LABELS[UserReport::TYPE_USER],
                'id' => $model->id,
                'exists' => true,
                'is_removed' => (bool) ($model->is_suspended || $model->trashed()),
                'title' => trim(($model->first_name ?? '').' '.($model->last_name ?? '')) ?: $model->email,
                'subtitle' => $model->title ?: ($model->username ? '@'.$model->username : $model->email),
                'excerpt' => $report->industry_conversation_id
                    ? 'Reported in company messaging thread'
                    : ($report->conversation_id ? 'Reported in direct messaging thread' : 'User profile account'),
                'image_url' => $model->profile_image_url,
                'status' => $model->trashed() ? 'deleted' : ($model->is_suspended ? 'suspended' : 'active'),
                'public_url' => '/mu/profile/'.($model->username ?: $model->id),
            ],

            $type === UserReport::TYPE_POST && $model instanceof Post => (function () use ($model): array {
                $firstMedia = $model->media->first();
                $author = trim(($model->user?->first_name ?? '').' '.($model->user?->last_name ?? ''));
                $excerpt = $model->plainTextExcerpt(180);

                return [
                    'type' => UserReport::TYPE_POST,
                    'type_label' => UserReport::REPORTABLE_LABELS[UserReport::TYPE_POST],
                    'id' => $model->id,
                    'exists' => true,
                    'is_removed' => $model->isHidden(),
                    'title' => $author !== '' ? "Post by {$author}" : "Post #{$model->id}",
                    'subtitle' => 'Visibility: '.ucfirst((string) ($model->visibility ?? 'public')),
                    'excerpt' => $excerpt !== '' ? $excerpt : '[Media post with no caption]',
                    'image_url' => $firstMedia?->type === 'image' ? $firstMedia->url : null,
                    'status' => $model->isHidden() ? 'hidden' : ($model->visibility ?? 'public'),
                    'public_url' => "/mu/post/{$model->id}",
                ];
            })(),

            $type === UserReport::TYPE_JOB && $model instanceof IndustryJobPost => (function () use ($model): array {
                $status = $model->status instanceof IndustryJobPostStatus
                    ? $model->status->value
                    : (string) $model->status;

                return [
                    'type' => UserReport::TYPE_JOB,
                    'type_label' => UserReport::REPORTABLE_LABELS[UserReport::TYPE_JOB],
                    'id' => $model->id,
                    'exists' => true,
                    'is_removed' => $status === IndustryJobPostStatus::REJECTED->value,
                    'title' => $model->job_title ?: "Job #{$model->id}",
                    'subtitle' => $model->industry?->name ?: 'Company Job Posting',
                    'excerpt' => Str::limit(trim(strip_tags((string) $model->job_description)), 180),
                    'image_url' => $model->industry?->logo,
                    'status' => $status,
                    'public_url' => "/mu/jobs-details/{$model->id}",
                ];
            })(),

            $type === UserReport::TYPE_PRODUCT && $model instanceof IndustryProduct => [
                'type' => UserReport::TYPE_PRODUCT,
                'type_label' => UserReport::REPORTABLE_LABELS[UserReport::TYPE_PRODUCT],
                'id' => $model->id,
                'exists' => true,
                'is_removed' => $model->trashed() || $model->status === 'rejected',
                'title' => $model->product_name ?: "Product #{$model->id}",
                'subtitle' => trim(implode(' · ', array_filter([$model->industry?->name, $model->manufacturer]))),
                'excerpt' => Str::limit(trim(strip_tags((string) ($model->short_description ?: $model->description))), 180),
                'image_url' => $model->image_url ?? null,
                'status' => $model->trashed() ? 'deleted' : ($model->status ?? 'active'),
                'public_url' => '/mu/products/'.($model->product_id ?: $model->id),
            ],

            $type === UserReport::TYPE_PUBLICATION && $model instanceof Publication => (function () use ($model): array {
                $authorsText = is_array($model->authors)
                    ? implode(', ', array_filter(array_map(
                        fn ($item): string => is_scalar($item) ? trim((string) $item) : '',
                        $model->authors
                    )))
                    : trim((string) ($model->authors ?? ''));

                return [
                    'type' => UserReport::TYPE_PUBLICATION,
                    'type_label' => UserReport::REPORTABLE_LABELS[UserReport::TYPE_PUBLICATION],
                    'id' => $model->id,
                    'exists' => true,
                    'is_removed' => $model->trashed() || $model->status === 'inactive',
                    'title' => $model->title ?: "Publication #{$model->id}",
                    'subtitle' => trim(implode(' · ', array_filter([$authorsText, $model->industry?->name, $model->network_type ? ucfirst((string) $model->network_type) : null]))),
                    'excerpt' => Str::limit(trim(strip_tags((string) $model->abstract)), 180),
                    'image_url' => null,
                    'status' => $model->trashed() ? 'deleted' : ($model->status ?? 'active'),
                    'public_url' => '/mu/publications/'.($model->publication_id ?: $model->id),
                ];
            })(),

            $type === UserReport::TYPE_INDUSTRY && $model instanceof Industry => [
                'type' => UserReport::TYPE_INDUSTRY,
                'type_label' => UserReport::REPORTABLE_LABELS[UserReport::TYPE_INDUSTRY],
                'id' => $model->id,
                'exists' => true,
                'is_removed' => $model->trashed() || $model->status === 'paused',
                'title' => $model->name ?: "Company #{$model->id}",
                'subtitle' => $model->industry ?: 'Organization Profile',
                'excerpt' => Str::limit(trim(strip_tags((string) ($model->tagline ?: $model->description))), 180),
                'image_url' => $model->logo,
                'status' => $model->trashed() ? 'deleted' : ($model->status ?? 'active'),
                'public_url' => "/mu/industry-profile/{$model->id}",
            ],

            $type === UserReport::TYPE_MESSAGE && $model instanceof Message => [
                'type' => UserReport::TYPE_MESSAGE,
                'type_label' => UserReport::REPORTABLE_LABELS[UserReport::TYPE_MESSAGE],
                'id' => $model->id,
                'exists' => true,
                'is_removed' => $model->trashed(),
                'title' => 'Direct Message from '.(trim(($model->sender?->first_name ?? '').' '.($model->sender?->last_name ?? '')) ?: 'User'),
                'subtitle' => "Conversation #{$model->conversation_id}",
                'excerpt' => $model->message ?: "[{$model->display_type}".($model->file_name ? ": {$model->file_name}" : '').']',
                'image_url' => $model->sender?->profile_image_url,
                'status' => $model->trashed() ? 'deleted' : 'active',
                'public_url' => $model->conversation_id ? "/mu/message/{$model->conversation_id}" : null,
            ],

            $type === UserReport::TYPE_INDUSTRY_MESSAGE && $model instanceof IndustryMessage => [
                'type' => UserReport::TYPE_INDUSTRY_MESSAGE,
                'type_label' => UserReport::REPORTABLE_LABELS[UserReport::TYPE_INDUSTRY_MESSAGE],
                'id' => $model->id,
                'exists' => true,
                'is_removed' => $model->trashed(),
                'title' => 'Company Message from '.($model->sender_type === 'industry'
                    ? ($model->conversation?->industry?->name ?? 'Company')
                    : (trim(($model->sender?->first_name ?? '').' '.($model->sender?->last_name ?? '')) ?: 'User')),
                'subtitle' => $model->conversation?->industry?->name ?: "Company Chat #{$model->industry_conversation_id}",
                'excerpt' => $model->message ?: "[{$model->display_type}".($model->file_name ? ": {$model->file_name}" : '').']',
                'image_url' => $model->sender_type === 'industry'
                    ? $model->conversation?->industry?->logo
                    : $model->sender?->profile_image_url,
                'status' => $model->trashed() ? 'deleted' : 'active',
                'public_url' => $model->industry_conversation_id ? "/mu/message/company/{$model->industry_conversation_id}" : null,
            ],

            ($type === UserReport::TYPE_COMMENT && $model instanceof Comment)
                || ($type === UserReport::TYPE_REPLY && $model instanceof Reply) => (function () use ($type, $model): array {
                    $body = $model instanceof Comment ? $model->comment : $model->reply;
                    $author = trim(($model->user?->first_name ?? '').' '.($model->user?->last_name ?? ''));
                    $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $body)));
                    $postId = $model instanceof Comment ? $model->post_id : ($model->post_id ?? $model->comment?->post_id);

                    return [
                        'type' => $type,
                        'type_label' => UserReport::REPORTABLE_LABELS[$type],
                        'id' => $model->id,
                        'post_id' => $postId ? (int) $postId : null,
                        'exists' => true,
                        'is_removed' => false,
                        'title' => ($type === UserReport::TYPE_REPLY ? 'Reply' : 'Comment').($author !== '' ? " by {$author}" : ''),
                        'subtitle' => $postId ? "On post #{$postId}" : null,
                        'excerpt' => $text !== '' ? Str::limit($text, 180) : '[Image only]',
                        'image_url' => $model->user?->profile_image_url,
                        'status' => 'active',
                        'public_url' => null,
                    ];
                })(),

            $type === UserReport::TYPE_GROUP && $model instanceof Group => [
                'type' => UserReport::TYPE_GROUP,
                'type_label' => UserReport::REPORTABLE_LABELS[UserReport::TYPE_GROUP],
                'id' => $model->id,
                'exists' => true,
                'is_removed' => $model->isSuspended(),
                'title' => $model->name ?: "Group #{$model->id}",
                'subtitle' => trim(implode(' · ', array_filter([
                    ucfirst((string) $model->type).' group',
                    isset($model->members_count) ? $model->members_count.' '.Str::plural('member', (int) $model->members_count) : null,
                ]))),
                'excerpt' => Str::limit(trim(strip_tags((string) $model->description)), 180),
                'image_url' => $model->logo_url,
                'status' => $model->isSuspended() ? 'suspended' : 'active',
                'public_url' => '/mu/my-network/group/'.($model->slug ?: $model->id),
            ],

            default => [
                'type' => $type,
                'type_label' => UserReport::REPORTABLE_LABELS[$type] ?? ucfirst($type),
                'id' => $targetId ?: null,
                'exists' => true,
                'is_removed' => false,
                'title' => "Report Target #{$targetId}",
                'subtitle' => null,
                'excerpt' => null,
                'image_url' => null,
                'status' => 'active',
                'public_url' => null,
            ],
        };
    }

    /**
     * Execute content takedown and/or owner account suspension requested by a moderator.
     */
    public function applyModerationAction(
        UserReport $report,
        string $action,
        ?string $reasonNote,
        ?User $admin,
    ): void {
        $removeContent = in_array($action, [
            UserReport::ACTION_REMOVE_CONTENT,
            UserReport::ACTION_REMOVE_AND_SUSPEND,
        ], true);

        $suspendOwner = in_array($action, [
            UserReport::ACTION_SUSPEND_OWNER,
            UserReport::ACTION_REMOVE_AND_SUSPEND,
        ], true);

        if ($removeContent && ($report->reportable_type ?: UserReport::TYPE_USER) === UserReport::TYPE_USER) {
            $this->abortJson(422, 'A profile cannot be removed. Suspend the account instead.');
        }

        if ($suspendOwner) {
            $reportedUser = $report->reportedUser;
            if (! $reportedUser instanceof User) {
                $this->abortJson(404, 'Reported user account could not be found.');
            }

            if (! $this->accountModeration->canBeSuspended($reportedUser)) {
                $this->abortJson(403, 'Admin accounts cannot be suspended.');
            }
        }

        // Take the content down first: if that fails, nobody is suspended for it.
        if ($removeContent) {
            $this->takedownTarget($report, $reasonNote, $admin);
        }

        if ($suspendOwner) {
            $this->accountModeration->suspend($report->reportedUser, $admin, $reasonNote, ['report_id' => $report->id]);
        }
    }

    /**
     * Take the reported item down the way its own module would — reversibly
     * where possible — and tell the owner what was removed and why.
     */
    private function takedownTarget(UserReport $report, ?string $reasonNote, ?User $admin): void
    {
        $type = $report->reportable_type ?: UserReport::TYPE_USER;
        $targetId = $report->reportable_id ?? $report->reported_user_id;
        if (! $targetId) {
            return;
        }

        $target = $this->resolveTarget($type, (int) $targetId, withTrashed: true);
        if (! $target instanceof Model) {
            return;
        }

        $cleanReason = trim((string) ($reasonNote ?? ''));
        if ($cleanReason === '') {
            $cleanReason = 'Removed by Mind Unite Trust & Safety moderation.';
        }

        if (in_array($type, [UserReport::TYPE_POST, UserReport::TYPE_COMMENT, UserReport::TYPE_REPLY], true) && ! $admin instanceof User) {
            $this->abortJson(403, 'Only an administrator can remove this content.');
        }

        if ($type === UserReport::TYPE_POST && $target instanceof Post) {
            // Hidden, not deleted: reversible, the author is notified and can appeal.
            $this->postModeration->hide($target, $admin, $cleanReason);
        } elseif ($type === UserReport::TYPE_COMMENT && $target instanceof Comment) {
            $this->postModeration->deleteComment($target, $admin, $cleanReason);
        } elseif ($type === UserReport::TYPE_REPLY && $target instanceof Reply) {
            $this->postModeration->deleteReply($target, $admin, $cleanReason);
        } elseif ($type === UserReport::TYPE_JOB && $target instanceof IndustryJobPost) {
            if ($this->enumValue($target->status) !== IndustryJobPostStatus::REJECTED->value) {
                $target->status = IndustryJobPostStatus::REJECTED;
                $target->rejection_reason = $cleanReason;
                $target->reviewed_at = now();
                $target->save();

                $this->notifyOwners(
                    [$target->industry?->created_by, $target->created_by],
                    new JobRejectedNotification($target, $cleanReason, $admin),
                );
            }
        } elseif ($type === UserReport::TYPE_PRODUCT && $target instanceof IndustryProduct) {
            // The product service notifies the owner with the reason.
            if (! $target->trashed() && $target->status !== 'rejected') {
                $this->productService->rejectProduct($target, $cleanReason, $admin);
            }
        } elseif ($type === UserReport::TYPE_PUBLICATION && $target instanceof Publication) {
            if (! $target->trashed()) {
                $target->status = Publication::STATUS_INACTIVE;
                $target->save();
                $target->delete();

                $this->notifyOwners(
                    [$target->creator_id ?: $target->industry?->created_by],
                    new ContentModeratedNotification('publication', 'publication', $target->title, ContentModeratedNotification::ACTION_REMOVED, $cleanReason),
                );
            }
        } elseif ($type === UserReport::TYPE_INDUSTRY && $target instanceof Industry) {
            if ($target->status !== 'paused') {
                $target->status = 'paused';
                $target->paused_at = now();
                $target->save();

                $this->notifyOwners(
                    [$target->created_by],
                    new ContentModeratedNotification('company', 'company page', $target->name, ContentModeratedNotification::ACTION_PAUSED, $cleanReason),
                );
            }
        } elseif ($type === UserReport::TYPE_GROUP && $target instanceof Group) {
            // Suspended, not deleted: the creator is notified and it can be restored.
            $this->groupModeration->suspend($target, $admin, $cleanReason, ['report_id' => $report->id]);
        } elseif ($type === UserReport::TYPE_MESSAGE && $target instanceof Message) {
            if (! $target->trashed()) {
                $target->delete();
                event(new MessageDeleted($target->id, $target->conversation_id));
                $conversation = $target->conversation;
                if ($conversation && $conversation->last_message_id === $target->id) {
                    $conversation->update(['last_message_id' => $conversation->messages()->max('id')]);
                }

                $this->notifyOwners(
                    [$target->sender_id],
                    new ContentModeratedNotification('message', 'message', $target->message, ContentModeratedNotification::ACTION_REMOVED, $cleanReason),
                );
            }
            $this->support->purgeStoredAttachment($target, respectActiveReports: false);
        } elseif ($type === UserReport::TYPE_INDUSTRY_MESSAGE && $target instanceof IndustryMessage) {
            if (! $target->trashed()) {
                $target->delete();
                event(new IndustryMessageDeleted($target->industry_conversation_id, $target->id));
                $conversation = $target->conversation;
                if ($conversation && $conversation->last_message_id === $target->id) {
                    $conversation->update(['last_message_id' => $conversation->messages()->max('id')]);
                }

                $this->notifyOwners(
                    [$this->extractOwnerId($type, $target)],
                    new ContentModeratedNotification('company_message', 'message', $target->message, ContentModeratedNotification::ACTION_REMOVED, $cleanReason),
                );
            }
            $this->support->purgeStoredAttachment($target, respectActiveReports: false);
        }
    }

    /**
     * @param  array<int, int|string|null>  $userIds
     */
    private function notifyOwners(array $userIds, Notification $notification): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));

        foreach (User::whereIn('id', $ids)->get() as $owner) {
            try {
                $owner->notify($notification);
            } catch (\Throwable $e) {
                // A broadcast or push outage must never undo a completed takedown.
                Log::warning('Failed to notify owner about content takedown.', [
                    'owner_id' => $owner->id,
                    'notification' => class_basename($notification),
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Determine the owner user ID responsible for the reported entity.
     */
    private function extractOwnerId(string $type, Model $target): ?int
    {
        return match (true) {
            $type === UserReport::TYPE_USER && $target instanceof User => (int) $target->id,
            $type === UserReport::TYPE_POST && $target instanceof Post => $target->user_id ? (int) $target->user_id : null,
            $type === UserReport::TYPE_JOB && $target instanceof IndustryJobPost => $target->created_by
                ? (int) $target->created_by
                : ($target->industry?->created_by ? (int) $target->industry->created_by : null),
            $type === UserReport::TYPE_PRODUCT && $target instanceof IndustryProduct => $target->creator_id
                ? (int) $target->creator_id
                : ($target->industry?->created_by ? (int) $target->industry->created_by : null),
            $type === UserReport::TYPE_PUBLICATION && $target instanceof Publication => $target->creator_id
                ? (int) $target->creator_id
                : ($target->industry?->created_by ? (int) $target->industry->created_by : null),
            $type === UserReport::TYPE_INDUSTRY && $target instanceof Industry => $target->created_by ? (int) $target->created_by : null,
            $type === UserReport::TYPE_MESSAGE && $target instanceof Message => $target->sender_id ? (int) $target->sender_id : null,
            $type === UserReport::TYPE_INDUSTRY_MESSAGE && $target instanceof IndustryMessage => $target->sender_type === 'industry'
                ? ($target->conversation?->industry?->created_by ? (int) $target->conversation->industry->created_by : null)
                : ($target->sender_id ? (int) $target->sender_id : null),
            $type === UserReport::TYPE_COMMENT && $target instanceof Comment => $target->user_id ? (int) $target->user_id : null,
            $type === UserReport::TYPE_REPLY && $target instanceof Reply => $target->user_id ? (int) $target->user_id : null,
            $type === UserReport::TYPE_GROUP && $target instanceof Group => $target->creator_id ? (int) $target->creator_id : null,
            default => null,
        };
    }

    private function abortJson(int $status, string $message): never
    {
        throw new HttpResponseException(response()->json([
            'success' => false,
            'message' => $message,
        ], $status));
    }
}
