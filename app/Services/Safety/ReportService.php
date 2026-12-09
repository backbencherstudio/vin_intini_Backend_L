<?php

declare(strict_types=1);

namespace App\Services\Safety;

use App\Enums\IndustryJobPostStatus;
use App\Events\IndustryMessageDeleted;
use App\Events\MessageDeleted;
use App\Events\UserBlockUpdated;
use App\Models\Conversation;
use App\Models\Industry;
use App\Models\IndustryConversation;
use App\Models\IndustryJobPost;
use App\Models\IndustryMessage;
use App\Models\IndustryProduct;
use App\Models\LoginActivity;
use App\Models\Message;
use App\Models\Post;
use App\Models\Publication;
use App\Models\User;
use App\Models\UserBlock;
use App\Models\UserReport;
use App\Services\Industry\IndustryProductService;
use App\Services\Messaging\MessageSupportService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class ReportService
{
    public function __construct(
        protected MessageSupportService $support,
        protected IndustryProductService $productService,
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
        if (! $target instanceof Model) {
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

        $duplicateExists = UserReport::query()
            ->where('reporter_id', $reporter->id)
            ->where('reportable_type', $type)
            ->where('reportable_id', $resolvedId)
            ->whereIn('status', [UserReport::STATUS_PENDING, UserReport::STATUS_REVIEWED])
            ->exists();

        if ($duplicateExists) {
            $this->abortJson(
                422,
                'You already have an active report for this item. Our Trust & Safety team is reviewing it.'
            );
        }

        $details = isset($payload['details']) ? trim((string) $payload['details']) : '';

        $report = UserReport::create([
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

            default => null,
        };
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

        if ($suspendOwner) {
            $reportedUser = $report->reportedUser;
            if (! $reportedUser instanceof User) {
                $this->abortJson(404, 'Reported user account could not be found.');
            }

            if ($reportedUser->hasRole('admin') || $reportedUser->email === 'admin@gmail.com') {
                $this->abortJson(403, 'Admin accounts cannot be suspended.');
            }

            if (! $reportedUser->is_suspended) {
                $reportedUser->is_suspended = true;
                $reportedUser->suspended_at = now();
                $reportedUser->save();

                LoginActivity::where('user_id', $reportedUser->id)->update(['is_active' => false]);
            }
        }

        if ($removeContent) {
            $this->takedownTarget($report, $reasonNote, $admin);
        }
    }

    /**
     * Remove, reject, or pause the offending reported entity safely according to its domain model.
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

        if ($type === UserReport::TYPE_POST && $target instanceof Post) {
            $target->delete();
        } elseif ($type === UserReport::TYPE_JOB && $target instanceof IndustryJobPost) {
            $target->status = IndustryJobPostStatus::REJECTED;
            $target->rejection_reason = $cleanReason;
            $target->reviewed_at = now();
            $target->save();
        } elseif ($type === UserReport::TYPE_PRODUCT && $target instanceof IndustryProduct) {
            if (! $target->trashed() && $target->status !== 'rejected') {
                $this->productService->rejectProduct($target, $cleanReason, $admin);
            }
        } elseif ($type === UserReport::TYPE_PUBLICATION && $target instanceof Publication) {
            $target->status = 'inactive';
            $target->save();
            if (! $target->trashed()) {
                $target->delete();
            }
        } elseif ($type === UserReport::TYPE_INDUSTRY && $target instanceof Industry) {
            $target->status = 'paused';
            $target->paused_at = now();
            $target->save();
        } elseif ($type === UserReport::TYPE_MESSAGE && $target instanceof Message) {
            if (! $target->trashed()) {
                $target->delete();
                event(new MessageDeleted($target->id, $target->conversation_id));
                $conversation = $target->conversation;
                if ($conversation && $conversation->last_message_id === $target->id) {
                    $conversation->update(['last_message_id' => $conversation->messages()->max('id')]);
                }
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
            }
            $this->support->purgeStoredAttachment($target, respectActiveReports: false);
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
