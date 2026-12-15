<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Enums\IndustryJobPostStatus;
use App\Http\Controllers\Controller;
use App\Models\AdCampaign;
use App\Models\Comment;
use App\Models\Connection;
use App\Models\GroupUser;
use App\Models\Industry;
use App\Models\IndustryFollow;
use App\Models\IndustryJobApplication;
use App\Models\IndustryJobPost;
use App\Models\IndustryProduct;
use App\Models\LoginActivity;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\Publication;
use App\Models\Reply;
use App\Models\Scopes\VisiblePostScope;
use App\Models\SecurityAuditLog;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserBlock;
use App\Models\UserFollow;
use App\Models\UserReport;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Complete, paginated records behind every section of the admin "User details"
 * view, so moderators can review everything an account has done or owns.
 *
 * Private message content is deliberately excluded; reported messages are
 * reviewed through the Trust & Safety queue instead.
 */
class UserInsightsController extends Controller
{
    public const SECTIONS = [
        'posts', 'comments', 'replies',
        'connections', 'followers', 'following', 'blocks', 'groups', 'company_follows',
        'reports_against', 'reports_filed',
        'logins', 'security_events',
        'subscriptions', 'transactions', 'boosts',
        'jobs', 'job_applications', 'products', 'publications',
    ];

    public function show(Request $request, int $id, string $section): JsonResponse
    {
        $user = User::withTrashed()->findOrFail($id);
        $perPage = min(max($request->integer('per_page', 10), 1), 50);

        [$query, $map] = match ($section) {
            'posts' => $this->posts($user),
            'comments' => $this->comments($user),
            'replies' => $this->replies($user),
            'connections' => $this->connections($user, (string) $request->input('status', 'accepted')),
            'followers' => $this->followers($user),
            'following' => $this->following($user),
            'blocks' => $this->blocks($user, (string) $request->input('direction', 'by_user')),
            'groups' => $this->groups($user),
            'company_follows' => $this->companyFollows($user),
            'reports_against' => $this->reports($user, against: true, state: (string) $request->input('state', 'all')),
            'reports_filed' => $this->reports($user, against: false, state: (string) $request->input('state', 'all')),
            'logins' => $this->logins($user),
            'security_events' => $this->securityEvents($user),
            'subscriptions' => $this->subscriptions($user),
            'transactions' => $this->transactions($user),
            'boosts' => $this->boosts($user),
            'jobs' => $this->jobs($user),
            'job_applications' => $this->jobApplications($user),
            'products' => $this->products($user),
            'publications' => $this->publications($user),
        };

        /** @var LengthAwarePaginator $page */
        $page = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'section' => $section,
            'data' => $page->getCollection()->map($map)->values(),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    /* ------------------------------------------------------------------ */
    /* Content */
    /* ------------------------------------------------------------------ */

    /**
     * @return array{0: Builder, 1: callable}
     */
    private function posts(User $user): array
    {
        return [
            Post::withModerated()
                ->where('user_id', $user->id)
                ->with(['media', 'industryLink.industry' => fn ($q) => $q->withTrashed(), 'groups'])
                ->latest('id'),
            function (Post $post): array {
                $image = $post->media->first(fn (PostMedia $media): bool => $media->type === 'image');

                return [
                    'id' => $post->id,
                    'excerpt' => $post->plainTextExcerpt(220),
                    'type' => $post->postType(),
                    'context_name' => $post->industryLink?->industry?->name ?? $post->groups->first()?->name,
                    'visibility' => $post->visibility,
                    'status' => $post->isHidden() ? 'hidden' : 'active',
                    'hidden_reason' => $post->hidden_reason,
                    'media_count' => $post->media->count(),
                    'thumbnail_url' => $image?->url,
                    'total_like' => (int) $post->total_like,
                    'total_comment' => (int) $post->total_comment,
                    'created_at' => $this->date($post->created_at),
                ];
            },
        ];
    }

    private function comments(User $user): array
    {
        return [
            Comment::where('user_id', $user->id)
                ->with(['post' => fn ($q) => $q->withoutGlobalScope(VisiblePostScope::class)])
                ->latest('id'),
            fn (Comment $comment): array => [
                'id' => $comment->id,
                'body' => $comment->comment,
                'image_url' => $comment->image_url,
                'like_count' => (int) $comment->like_count,
                'reply_count' => (int) $comment->reply_count,
                'as_company' => $comment->industry_id !== null,
                'post' => $this->postRef($comment->post),
                'created_at' => $this->date($comment->created_at),
            ],
        ];
    }

    private function replies(User $user): array
    {
        return [
            Reply::where('user_id', $user->id)
                ->with([
                    'post' => fn ($q) => $q->withoutGlobalScope(VisiblePostScope::class),
                    'replyToUser' => fn ($q) => $q->withTrashed(),
                ])
                ->latest('id'),
            fn (Reply $reply): array => [
                'id' => $reply->id,
                'body' => $reply->reply,
                'image_url' => $reply->image_url,
                'like_count' => (int) $reply->like_count,
                'as_company' => $reply->industry_id !== null,
                'reply_to' => $this->person($reply->replyToUser),
                'post' => $this->postRef($reply->post),
                'created_at' => $this->date($reply->created_at),
            ],
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Network */
    /* ------------------------------------------------------------------ */

    private function connections(User $user, string $status): array
    {
        $query = Connection::query()->with([
            'sender' => fn ($q) => $q->withTrashed(),
            'receiver' => fn ($q) => $q->withTrashed(),
        ]);

        match ($status) {
            'pending_sent' => $query->where('sender_id', $user->id)->where('status', Connection::STATUS_PENDING),
            'pending_received' => $query->where('receiver_id', $user->id)->where('status', Connection::STATUS_PENDING),
            default => $query->accepted()->where(fn ($q) => $q->where('sender_id', $user->id)->orWhere('receiver_id', $user->id)),
        };

        return [
            $query->latest('id'),
            fn (Connection $connection): array => [
                'id' => $connection->id,
                'person' => $this->person((int) $connection->sender_id === (int) $user->id ? $connection->receiver : $connection->sender),
                'status' => $connection->status,
                'direction' => (int) $connection->sender_id === (int) $user->id ? 'sent' : 'received',
                'created_at' => $this->date($connection->created_at),
                'responded_at' => $this->date($connection->responded_at),
            ],
        ];
    }

    private function followers(User $user): array
    {
        return [
            UserFollow::where('following_id', $user->id)->with(['follower' => fn ($q) => $q->withTrashed()])->latest('id'),
            fn (UserFollow $follow): array => [
                'id' => $follow->id,
                'person' => $this->person($follow->follower),
                'created_at' => $this->date($follow->created_at),
            ],
        ];
    }

    private function following(User $user): array
    {
        return [
            UserFollow::where('follower_id', $user->id)->with(['following' => fn ($q) => $q->withTrashed()])->latest('id'),
            fn (UserFollow $follow): array => [
                'id' => $follow->id,
                'person' => $this->person($follow->following),
                'created_at' => $this->date($follow->created_at),
            ],
        ];
    }

    private function blocks(User $user, string $direction): array
    {
        $byUser = $direction !== 'of_user';

        return [
            UserBlock::query()
                ->where($byUser ? 'blocker_id' : 'blocked_id', $user->id)
                ->with([$byUser ? 'blocked' : 'blocker' => fn ($q) => $q->withTrashed()])
                ->latest('id'),
            fn (UserBlock $block): array => [
                'id' => $block->id,
                'person' => $this->person($byUser ? $block->blocked : $block->blocker),
                'direction' => $byUser ? 'blocked_by_user' : 'blocked_this_user',
                'created_at' => $this->date($block->created_at),
            ],
        ];
    }

    private function groups(User $user): array
    {
        return [
            GroupUser::where('user_id', $user->id)->with('group')->latest('id'),
            fn (GroupUser $membership): array => [
                'id' => $membership->id,
                'group' => $membership->group ? [
                    'id' => $membership->group->id,
                    'name' => $membership->group->name,
                    'type' => $membership->group->type,
                    'logo_url' => $membership->group->logo_url,
                ] : null,
                'is_creator' => (int) $membership->group?->creator_id === (int) $user->id,
                'role' => $membership->role,
                'status' => $membership->status,
                'created_at' => $this->date($membership->created_at),
            ],
        ];
    }

    private function companyFollows(User $user): array
    {
        return [
            IndustryFollow::where('user_id', $user->id)->with(['industry' => fn ($q) => $q->withTrashed()])->latest('id'),
            fn (IndustryFollow $follow): array => [
                'id' => $follow->id,
                'company' => $this->company($follow->industry),
                'created_at' => $this->date($follow->created_at),
            ],
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Trust & Safety */
    /* ------------------------------------------------------------------ */

    /**
     * @param  string  $state  "open" (pending / reviewed), "closed" (resolved / dismissed), or anything else for all.
     */
    private function reports(User $user, bool $against, string $state = 'all'): array
    {
        $openStatuses = [UserReport::STATUS_PENDING, UserReport::STATUS_REVIEWED];

        return [
            UserReport::query()
                ->where($against ? 'reported_user_id' : 'reporter_id', $user->id)
                ->when($state === 'open', fn ($q) => $q->whereIn('status', $openStatuses))
                ->when($state === 'closed', fn ($q) => $q->whereNotIn('status', $openStatuses))
                ->with([
                    'reporter' => fn ($q) => $q->withTrashed(),
                    'reportedUser' => fn ($q) => $q->withTrashed(),
                    'reviewer' => fn ($q) => $q->withTrashed(),
                ])
                ->latest('id'),
            fn (UserReport $report): array => [
                'id' => $report->id,
                'target_type' => $report->reportable_type,
                'target_label' => UserReport::REPORTABLE_LABELS[$report->reportable_type] ?? ucfirst((string) $report->reportable_type),
                'target_id' => $report->reportable_id,
                'reason' => UserReport::REASON_LABELS[$report->reason] ?? ucfirst((string) $report->reason),
                'details' => $report->details,
                'status' => $report->status,
                'is_open' => in_array($report->status, $openStatuses, true),
                'moderation_action' => $report->moderation_action,
                'admin_note' => $report->admin_note,
                'person' => $this->person($against ? $report->reporter : $report->reportedUser),
                'reviewer' => $report->reviewer ? $this->fullName($report->reviewer) : null,
                'created_at' => $this->date($report->created_at),
                'reviewed_at' => $this->date($report->reviewed_at),
            ],
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Security */
    /* ------------------------------------------------------------------ */

    private function logins(User $user): array
    {
        return [
            LoginActivity::where('user_id', $user->id)->latest('login_at')->latest('id'),
            fn (LoginActivity $login): array => [
                'id' => $login->id,
                'device' => $login->device,
                'browser' => $login->browser,
                'ip_address' => $login->ip_address,
                'location' => $login->location,
                'status' => $login->status,
                'is_active' => (bool) $login->is_active,
                'is_trusted' => (bool) $login->is_trusted,
                'login_at' => $this->date($login->login_at),
            ],
        ];
    }

    private function securityEvents(User $user): array
    {
        return [
            SecurityAuditLog::where('user_id', $user->id)->latest('id'),
            fn (SecurityAuditLog $log): array => [
                'id' => $log->id,
                'event' => $log->event,
                'event_label' => Str::of((string) $log->event)->replace(['.', '_'], ' ')->title()->toString(),
                'severity' => $log->severity,
                'ip_address' => $log->ip_address,
                'user_agent' => $log->user_agent,
                'metadata' => $log->metadata,
                'created_at' => $this->date($log->created_at),
            ],
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Billing */
    /* ------------------------------------------------------------------ */

    private function subscriptions(User $user): array
    {
        return [
            Subscription::where('user_id', $user->id)->with('plan')->latest('id'),
            fn (Subscription $sub): array => [
                'id' => $sub->id,
                'plan_name' => $sub->plan?->name,
                'billing_rate' => $sub->plan?->billing_rate,
                'billing_cycle' => $sub->plan?->billing_cycle,
                'platform' => $sub->platform,
                'store' => $sub->store,
                'status' => $sub->status,
                'current_period_start' => $this->date($sub->current_period_start),
                'current_period_end' => $this->date($sub->current_period_end),
                'cancel_at_period_end' => (bool) $sub->cancel_at_period_end,
                'canceled_at' => $this->date($sub->canceled_at),
                'ends_at' => $this->date($sub->ends_at),
                'created_at' => $this->date($sub->created_at),
            ],
        ];
    }

    private function transactions(User $user): array
    {
        return [
            Transaction::where('user_id', $user->id)->with(['plan', 'adCampaign'])->latest('id'),
            fn (Transaction $tx): array => [
                'id' => $tx->id,
                'reference' => $tx->provider_transaction_id,
                'kind' => $tx->ad_campaign_id ? 'boost' : 'subscription',
                'description' => $tx->ad_campaign_id
                    ? 'Boost campaign #'.$tx->ad_campaign_id
                    : ($tx->plan?->name ? $tx->plan->name.' subscription' : 'Subscription'),
                'amount' => $tx->amount,
                'currency' => strtoupper((string) ($tx->currency ?: 'usd')),
                'status' => $tx->status,
                'card' => $tx->card_last4 ? trim(($tx->card_brand ?? 'Card').' •••• '.$tx->card_last4) : null,
                'refunded_amount' => $tx->refunded_amount,
                'paid_at' => $this->date($tx->paid_at ?? $tx->created_at),
            ],
        ];
    }

    private function boosts(User $user): array
    {
        return [
            AdCampaign::where('user_id', $user->id)->with(['boostable', 'industry' => fn ($q) => $q->withTrashed()])->latest('id'),
            function (AdCampaign $campaign): array {
                $item = $campaign->boostable;
                $title = $item instanceof IndustryProduct ? $item->product_name
                    : ($item instanceof Publication ? $item->title : null);

                return [
                    'id' => $campaign->id,
                    'item_type' => class_basename((string) $campaign->boostable_type),
                    'item_title' => $title,
                    'company' => $campaign->industry?->name,
                    'ad_type' => $campaign->ad_type,
                    'status' => $campaign->status instanceof \BackedEnum ? $campaign->status->value : $campaign->status,
                    'amount_paid' => $campaign->amount_paid,
                    'currency' => strtoupper((string) ($campaign->currency ?: 'usd')),
                    'platform' => $campaign->payment_platform,
                    'impressions' => (int) $campaign->total_impressions,
                    'clicks' => (int) $campaign->total_clicks,
                    'starts_at' => $this->date($campaign->starts_at),
                    'ends_at' => $this->date($campaign->ends_at),
                ];
            },
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Business */
    /* ------------------------------------------------------------------ */

    private function jobs(User $user): array
    {
        return [
            IndustryJobPost::where('created_by', $user->id)
                ->with(['industry' => fn ($q) => $q->withTrashed()])
                ->withCount('applications')
                ->latest('id'),
            fn (IndustryJobPost $job): array => [
                'id' => $job->id,
                'reference' => $job->job_id,
                'title' => $job->job_title,
                'company' => $job->industry?->name,
                'status' => $job->status instanceof IndustryJobPostStatus ? $job->status->value : $job->status,
                'rejection_reason' => $job->rejection_reason,
                'views' => (int) $job->views_count,
                'applications' => (int) $job->applications_count,
                'created_at' => $this->date($job->created_at),
            ],
        ];
    }

    private function jobApplications(User $user): array
    {
        return [
            IndustryJobApplication::where('applicant_id', $user->id)
                ->with(['job' => fn ($q) => $q->with(['industry' => fn ($i) => $i->withTrashed()])])
                ->latest('id'),
            fn (IndustryJobApplication $application): array => [
                'id' => $application->id,
                'reference' => $application->application_id,
                'job_title' => $application->job?->job_title,
                'company' => $application->job?->industry?->name,
                'status' => $application->status instanceof \BackedEnum ? $application->status->value : $application->status,
                'application_type' => $application->application_type,
                'created_at' => $this->date($application->created_at),
            ],
        ];
    }

    private function products(User $user): array
    {
        return [
            IndustryProduct::withTrashed()
                ->where('creator_id', $user->id)
                ->with(['industry' => fn ($q) => $q->withTrashed()])
                ->latest('id'),
            fn (IndustryProduct $product): array => [
                'id' => $product->id,
                'reference' => $product->product_id,
                'title' => $product->product_name,
                'company' => $product->industry?->name,
                'status' => $product->trashed() ? 'deleted' : $product->status,
                'rejection_reason' => $product->rejection_reason,
                'is_boosted' => (bool) $product->is_boosted,
                'views' => (int) $product->views_count,
                'created_at' => $this->date($product->created_at),
            ],
        ];
    }

    private function publications(User $user): array
    {
        return [
            Publication::withTrashed()
                ->where('creator_id', $user->id)
                ->with(['industry' => fn ($q) => $q->withTrashed()])
                ->latest('id'),
            fn (Publication $publication): array => [
                'id' => $publication->id,
                'reference' => $publication->publication_id,
                'title' => $publication->title,
                'company' => $publication->industry?->name,
                'status' => $publication->trashed() ? 'deleted' : $publication->status,
                'is_boosted' => (bool) $publication->is_boosted,
                'views' => (int) $publication->views_count,
                'created_at' => $this->date($publication->created_at),
            ],
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Helpers */
    /* ------------------------------------------------------------------ */

    /**
     * @return array<string, mixed>|null
     */
    private function person(?User $person): ?array
    {
        if (! $person instanceof User) {
            return null;
        }

        return [
            'id' => $person->id,
            'name' => $this->fullName($person),
            'username' => $person->username,
            'email' => $person->email,
            'profile_image_url' => $person->profile_image_url,
            'is_suspended' => (bool) $person->is_suspended,
            'is_deleted' => $person->trashed(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function company(?Industry $industry): ?array
    {
        if (! $industry instanceof Industry) {
            return null;
        }

        return [
            'id' => $industry->id,
            'name' => $industry->name,
            'is_deleted' => $industry->trashed(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function postRef(?Model $post): ?array
    {
        if (! $post instanceof Post) {
            return null;
        }

        return [
            'id' => $post->id,
            'excerpt' => $post->plainTextExcerpt(90),
            'is_hidden' => $post->isHidden(),
        ];
    }

    private function fullName(User $user): string
    {
        $name = trim(($user->first_name ?? '').' '.($user->last_name ?? ''));

        return $name !== '' ? $name : ($user->username ?? 'User #'.$user->id);
    }

    private function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse($value)->format('d M Y, h:i A');
    }
}
