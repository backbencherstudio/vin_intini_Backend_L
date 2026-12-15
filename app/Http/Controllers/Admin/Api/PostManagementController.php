<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Models\Comment;
use App\Models\Industry;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\Reply;
use App\Models\User;
use App\Models\UserReport;
use App\Services\Social\PostModerationService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admin moderation API for every post published on the platform:
 * personal posts, group posts, and company (industry) page posts.
 */
class PostManagementController extends Controller
{
    public const TYPES = ['user', 'group', 'company'];

    public const STATUSES = ['active', 'hidden'];

    /** @var array<string, list<string>> */
    public const VISIBILITIES_BY_TYPE = [
        'user' => ['public', 'connections'],
        'group' => ['groups'],
        'company' => ['public', 'followers', 'private'],
    ];

    public const COMMENT_PERMISSIONS = ['anyone', 'connections', 'no_one'];

    private const OPEN_REPORT_STATUSES = [UserReport::STATUS_PENDING, UserReport::STATUS_REVIEWED];

    public function __construct(
        protected PostModerationService $moderation,
    ) {}

    /**
     * Headline moderation metrics for the Post Management dashboard.
     */
    public function overview(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Post overview retrieved successfully.',
            'data' => $this->buildSummary(),
        ]);
    }

    /**
     * List all posts with filtering, search, sorting, and pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'type' => ['nullable', 'string', Rule::in(['all', ...self::TYPES])],
            'status' => ['nullable', 'string', Rule::in(['all', ...self::STATUSES])],
            'visibility' => ['nullable', 'string', Rule::in(['all', 'public', 'connections', 'groups', 'followers', 'private'])],
            'media' => ['nullable', 'string', Rule::in(['all', 'with_media', 'image', 'video', 'text_only'])],
            'reported' => ['nullable', 'string', Rule::in(['all', 'open', 'any', 'none'])],
            'author_id' => ['nullable', 'integer'],
            'industry_id' => ['nullable', 'integer'],
            'group_id' => ['nullable', 'integer'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'sort' => ['nullable', 'string', Rule::in(['latest', 'oldest', 'most_liked', 'most_commented', 'most_reported'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $perPage = (int) ($validated['per_page'] ?? 20);

        $query = $this->baseQuery();

        $this->applyFilters($query, $validated);
        $this->applySort($query, $validated['sort'] ?? 'latest');

        $posts = $query->paginate($perPage);

        $data = $posts->getCollection()->values()->map(function (Post $post, int $index) use ($posts): array {
            $row = $this->serializePost($post);
            $row['sl_no'] = (($posts->currentPage() - 1) * $posts->perPage()) + $index + 1;

            return $row;
        });

        return response()->json([
            'success' => true,
            'message' => 'Posts retrieved successfully.',
            'data' => $data,
            'summary' => $this->buildSummary(),
            'pagination' => [
                'current_page' => $posts->currentPage(),
                'per_page' => $posts->perPage(),
                'total' => $posts->total(),
                'last_page' => $posts->lastPage(),
                'from' => $posts->firstItem(),
                'to' => $posts->lastItem(),
            ],
        ]);
    }

    /**
     * Full post details with all media, moderation state, and report history.
     */
    public function show(int $id): JsonResponse
    {
        $post = $this->baseQuery()->findOrFail($id);

        return response()->json([
            'success' => true,
            'message' => 'Post details retrieved successfully.',
            'data' => $this->serializePostDetail($post),
        ]);
    }

    /**
     * Edit the caption, audience, or comment permissions of a post.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $post = $this->baseQuery()->findOrFail($id);
        $type = $post->postType();

        $validated = $request->validate([
            'description' => ['prohibited'],
            'visibility' => ['sometimes', 'string', Rule::in(self::VISIBILITIES_BY_TYPE[$type])],
            'who_can_comment' => ['sometimes', 'string', Rule::in(self::COMMENT_PERMISSIONS)],
            'reason' => ['nullable', 'string', 'max:1000'],
            'notify_author' => ['sometimes', 'boolean'],
        ], [
            'description.prohibited' => 'Admins cannot edit a post caption. Hide or delete the post instead.',
            'visibility.in' => 'This visibility is not available for '.$type.' posts.',
        ]);

        $settings = array_intersect_key($validated, array_flip(['visibility', 'who_can_comment']));

        if ($settings === []) {
            throw ValidationException::withMessages([
                'visibility' => 'Provide the audience or comment permission to update.',
            ]);
        }

        $reason = isset($validated['reason']) && trim($validated['reason']) !== '' ? trim($validated['reason']) : null;
        $changes = $this->moderation->updateSettings($post, $request->user(), $settings, $reason, $request->boolean('notify_author', true));

        return response()->json([
            'success' => true,
            'message' => $changes === [] ? 'No settings were changed.' : 'Post settings updated successfully.',
            'data' => $this->serializePostDetail($this->baseQuery()->findOrFail($id)),
        ]);
    }

    /**
     * Hide a post from every platform surface (reversible takedown).
     */
    public function hide(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'notify_author' => ['sometimes', 'boolean'],
        ]);

        $post = $this->baseQuery()->findOrFail($id);

        if ($post->isHidden()) {
            return response()->json([
                'success' => false,
                'message' => 'This post is already hidden.',
            ], 422);
        }

        $this->moderation->hide($post, $request->user(), trim($validated['reason']), $request->boolean('notify_author', true));

        return response()->json([
            'success' => true,
            'message' => 'Post hidden from the platform successfully.',
            'data' => $this->serializePostDetail($this->baseQuery()->findOrFail($id)),
        ]);
    }

    /**
     * Restore a hidden post so it becomes visible again.
     */
    public function restore(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'notify_author' => ['sometimes', 'boolean'],
        ]);

        $post = $this->baseQuery()->findOrFail($id);

        if (! $post->isHidden()) {
            return response()->json([
                'success' => false,
                'message' => 'This post is already visible.',
            ], 422);
        }

        $this->moderation->restore($post, $request->user(), $request->boolean('notify_author', true));

        return response()->json([
            'success' => true,
            'message' => 'Post restored successfully.',
            'data' => $this->serializePostDetail($this->baseQuery()->findOrFail($id)),
        ]);
    }

    /**
     * Permanently delete a post and everything attached to it.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
            'notify_author' => ['sometimes', 'boolean'],
        ]);

        $post = Post::withModerated()->with(['industryLink', 'groups', 'media'])->findOrFail($id);

        $this->moderation->delete(
            $post,
            $request->user(),
            isset($validated['reason']) ? trim($validated['reason']) : null,
            $request->boolean('notify_author', true),
        );

        return response()->json([
            'success' => true,
            'message' => 'Post deleted permanently.',
        ]);
    }

    /**
     * Hide, restore, or delete many posts in one request.
     */
    public function bulk(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['hide', 'restore', 'delete'])],
            'post_ids' => ['required', 'array', 'min:1', 'max:100'],
            'post_ids.*' => ['integer', 'distinct'],
            'reason' => ['nullable', 'required_if:action,hide', 'string', 'min:3', 'max:1000'],
            'notify_author' => ['sometimes', 'boolean'],
        ]);

        $result = $this->moderation->bulk(
            $validated['action'],
            array_map('intval', $validated['post_ids']),
            $request->user(),
            isset($validated['reason']) ? trim($validated['reason']) : null,
            $request->boolean('notify_author', true),
        );

        $verb = match ($validated['action']) {
            'hide' => 'hidden',
            'restore' => 'restored',
            default => 'deleted',
        };

        return response()->json([
            'success' => true,
            'message' => "{$result['processed']} post(s) {$verb} successfully.".($result['skipped'] > 0 ? " {$result['skipped']} skipped." : ''),
            'data' => $result,
        ]);
    }

    /**
     * Paginated comments (with replies) on a post, for moderation review.
     */
    public function comments(Request $request, int $id): JsonResponse
    {
        $post = Post::withModerated()->findOrFail($id);
        $perPage = min(max($request->integer('per_page', 20), 1), 100);

        $comments = Comment::query()
            ->where('post_id', $post->id)
            ->with([
                'user' => fn ($q) => $q->withTrashed(),
                'industry' => fn ($q) => $q->withTrashed(),
                'replies' => fn ($q) => $q->oldest('id')->with([
                    'user' => fn ($u) => $u->withTrashed(),
                    'industry' => fn ($i) => $i->withTrashed(),
                    'replyToUser' => fn ($u) => $u->withTrashed(),
                ]),
            ])
            ->latest('id')
            ->paginate($perPage);

        return response()->json([
            'success' => true,
            'message' => 'Post comments retrieved successfully.',
            'summary' => [
                'total_comments' => Comment::where('post_id', $post->id)->count(),
                'total_replies' => Reply::where('post_id', $post->id)->count(),
            ],
            'data' => $comments->getCollection()->map(fn (Comment $comment): array => [
                ...$this->serializeComment($comment),
                'reply_count' => (int) $comment->reply_count,
                'replies' => $comment->replies->map(fn (Reply $reply): array => $this->serializeComment($reply))->values(),
            ])->values(),
            'pagination' => [
                'current_page' => $comments->currentPage(),
                'per_page' => $comments->perPage(),
                'total' => $comments->total(),
                'last_page' => $comments->lastPage(),
                'from' => $comments->firstItem(),
                'to' => $comments->lastItem(),
            ],
        ]);
    }

    /**
     * Remove a comment (and its replies) from a post.
     */
    public function destroyComment(Request $request, int $commentId): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
            'notify_author' => ['sometimes', 'boolean'],
        ]);

        $comment = Comment::findOrFail($commentId);
        $this->moderation->deleteComment($comment, $request->user(), $validated['reason'] ?? null, $request->boolean('notify_author', true));

        return response()->json([
            'success' => true,
            'message' => 'Comment deleted successfully.',
        ]);
    }

    /**
     * Remove a single reply from a comment thread.
     */
    public function destroyReply(Request $request, int $replyId): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
            'notify_author' => ['sometimes', 'boolean'],
        ]);

        $reply = Reply::with('comment')->findOrFail($replyId);
        $this->moderation->deleteReply($reply, $request->user(), $validated['reason'] ?? null, $request->boolean('notify_author', true));

        return response()->json([
            'success' => true,
            'message' => 'Reply deleted successfully.',
        ]);
    }

    private function baseQuery(): Builder
    {
        return Post::withModerated()
            ->with($this->relations())
            ->withCount($this->counts());
    }

    /**
     * @return array<int|string, mixed>
     */
    private function relations(): array
    {
        return [
            'user' => fn ($q) => $q->withTrashed(),
            'hiddenBy' => fn ($q) => $q->withTrashed(),
            'media',
            'industryLink.industry' => fn ($q) => $q->withTrashed(),
            'groups',
        ];
    }

    /**
     * @return array<int|string, mixed>
     */
    private function counts(): array
    {
        return [
            'media',
            'reports',
            'reports as open_reports_count' => fn (Builder $q) => $q->whereIn('status', self::OPEN_REPORT_STATUSES),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            $postId = ctype_digit(ltrim($search, '#')) ? (int) ltrim($search, '#') : null;

            $query->where(function (Builder $q) use ($escaped, $postId): void {
                $q->where('posts.description', 'like', "%{$escaped}%")
                    ->orWhereHas('user', function (Builder $u) use ($escaped): void {
                        $u->withTrashed()->where(function (Builder $w) use ($escaped): void {
                            $w->where('first_name', 'like', "%{$escaped}%")
                                ->orWhere('last_name', 'like', "%{$escaped}%")
                                ->orWhere('email', 'like', "%{$escaped}%")
                                ->orWhere('username', 'like', "%{$escaped}%")
                                ->orWhereRaw("CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, '')) LIKE ?", ["%{$escaped}%"]);
                        });
                    })
                    ->orWhereHas('industry', fn (Builder $i) => $i->where('industries.name', 'like', "%{$escaped}%"))
                    ->orWhereHas('groups', fn (Builder $g) => $g->where('groups.name', 'like', "%{$escaped}%"));

                if ($postId !== null) {
                    $q->orWhere('posts.id', $postId);
                }
            });
        }

        match ($filters['type'] ?? 'all') {
            'company' => $query->whereHas('industryLink'),
            'group' => $query->whereDoesntHave('industryLink')
                ->where(fn (Builder $q) => $q->whereHas('groups')->orWhere('posts.visibility', 'groups')),
            'user' => $query->whereDoesntHave('industryLink')
                ->whereDoesntHave('groups')
                ->where('posts.visibility', '!=', 'groups'),
            default => null,
        };

        match ($filters['status'] ?? 'all') {
            'active' => $query->whereNull('posts.hidden_at'),
            'hidden' => $query->whereNotNull('posts.hidden_at'),
            default => null,
        };

        $visibility = $filters['visibility'] ?? 'all';
        if ($visibility !== 'all') {
            $query->where('posts.visibility', $visibility);
        }

        match ($filters['media'] ?? 'all') {
            'with_media' => $query->whereHas('media'),
            'image' => $query->whereHas('media', fn (Builder $m) => $m->where('type', 'image')),
            'video' => $query->whereHas('media', fn (Builder $m) => $m->where('type', 'video')),
            'text_only' => $query->whereDoesntHave('media'),
            default => null,
        };

        match ($filters['reported'] ?? 'all') {
            'open' => $query->whereHas('reports', fn (Builder $r) => $r->whereIn('status', self::OPEN_REPORT_STATUSES)),
            'any' => $query->whereHas('reports'),
            'none' => $query->whereDoesntHave('reports'),
            default => null,
        };

        if (! empty($filters['author_id'])) {
            $query->where('posts.user_id', (int) $filters['author_id']);
        }

        if (! empty($filters['industry_id'])) {
            $query->whereHas('industryLink', fn (Builder $q) => $q->where('industry_id', (int) $filters['industry_id']));
        }

        if (! empty($filters['group_id'])) {
            $query->whereHas('groups', fn (Builder $q) => $q->where('groups.id', (int) $filters['group_id']));
        }

        if (! empty($filters['date_from'])) {
            $query->where('posts.created_at', '>=', Carbon::parse($filters['date_from'])->startOfDay());
        }

        if (! empty($filters['date_to'])) {
            $query->where('posts.created_at', '<=', Carbon::parse($filters['date_to'])->endOfDay());
        }
    }

    private function applySort(Builder $query, string $sort): void
    {
        match ($sort) {
            'oldest' => $query->oldest('posts.id'),
            'most_liked' => $query->orderByDesc('posts.total_like')->latest('posts.id'),
            'most_commented' => $query->orderByDesc('posts.total_comment')->latest('posts.id'),
            'most_reported' => $query->orderByDesc('open_reports_count')->orderByDesc('reports_count')->latest('posts.id'),
            default => $query->latest('posts.id'),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSummary(): array
    {
        $all = fn (): Builder => Post::withModerated();

        return [
            'total_posts' => $all()->count(),
            'active_posts' => $all()->whereNull('hidden_at')->count(),
            'hidden_posts' => $all()->whereNotNull('hidden_at')->count(),
            'user_posts' => $all()->whereDoesntHave('industryLink')->whereDoesntHave('groups')->where('visibility', '!=', 'groups')->count(),
            'group_posts' => $all()->whereDoesntHave('industryLink')
                ->where(fn (Builder $q) => $q->whereHas('groups')->orWhere('visibility', 'groups'))
                ->count(),
            'company_posts' => $all()->whereHas('industryLink')->count(),
            'reported_posts' => $all()->whereHas('reports', fn (Builder $r) => $r->whereIn('status', self::OPEN_REPORT_STATUSES))->count(),
            'today_posts' => $all()->whereDate('created_at', Carbon::today())->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializePost(Post $post): array
    {
        $author = $post->user;
        $industry = $post->industryLink?->industry;
        $group = $post->groups->first();
        $type = $post->postType();
        $hiddenBy = $post->hiddenBy;
        $excerpt = $post->plainTextExcerpt(160);

        return [
            'id' => $post->id,
            'type' => $type,
            'type_label' => match ($type) {
                'company' => 'Company Post',
                'group' => 'Group Post',
                default => 'User Post',
            },
            'description' => $post->description,
            'excerpt' => $excerpt,
            'visibility' => $post->visibility,
            'who_can_comment' => $post->who_can_comment,
            'allowed_visibilities' => self::VISIBILITIES_BY_TYPE[$type],
            'status' => $post->isHidden() ? 'hidden' : 'active',
            'hidden_at' => $post->hidden_at?->toIso8601String(),
            'hidden_at_formatted' => $post->hidden_at?->format('M d, Y h:i A'),
            'hidden_reason' => $post->hidden_reason,
            'hidden_by' => $hiddenBy instanceof User ? [
                'id' => $hiddenBy->id,
                'name' => $this->fullName($hiddenBy),
            ] : null,
            'total_like' => (int) $post->total_like,
            'total_comment' => (int) $post->total_comment,
            'media_count' => (int) ($post->media_count ?? $post->media->count()),
            'media' => $post->media->map(fn (PostMedia $media): array => [
                'id' => $media->id,
                'type' => $media->type,
                'url' => $media->url,
            ])->values(),
            'reports_count' => (int) ($post->reports_count ?? 0),
            'open_reports_count' => (int) ($post->open_reports_count ?? 0),
            'author' => $author instanceof User ? [
                'id' => $author->id,
                'name' => $this->fullName($author),
                'username' => $author->username,
                'email' => $author->email,
                'profile_image_url' => $author->profile_image_url,
                'is_suspended' => (bool) $author->is_suspended,
                'is_deleted' => $author->trashed(),
            ] : null,
            'industry' => $industry instanceof Industry ? [
                'id' => $industry->id,
                'name' => $industry->name,
                'slug' => $industry->slug,
                'logo_url' => $this->publicUrl($industry->logo),
            ] : null,
            'group' => $group ? [
                'id' => $group->id,
                'name' => $group->name,
                'logo_url' => $group->logo_url,
            ] : null,
            'public_url' => $post->isHidden() ? null : "/mu/post/{$post->id}",
            'created_at' => $post->created_at?->toIso8601String(),
            'created_at_formatted' => $post->created_at?->format('M d, Y h:i A'),
            'created_at_human' => $post->created_at?->diffForHumans(),
            'updated_at' => $post->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializePostDetail(Post $post): array
    {
        $reports = $post->reports()
            ->with(['reporter' => fn ($q) => $q->withTrashed(), 'reviewer' => fn ($q) => $q->withTrashed()])
            ->latest('id')
            ->limit(50)
            ->get();

        return [
            ...$this->serializePost($post),
            'reports' => $reports->map(fn (UserReport $report): array => [
                'id' => $report->id,
                'reason' => $report->reason,
                'reason_label' => UserReport::REASON_LABELS[$report->reason] ?? ucfirst((string) $report->reason),
                'details' => $report->details,
                'status' => $report->status,
                'moderation_action' => $report->moderation_action,
                'admin_note' => $report->admin_note,
                'reporter' => $report->reporter ? [
                    'id' => $report->reporter->id,
                    'name' => $this->fullName($report->reporter),
                    'username' => $report->reporter->username,
                    'profile_image_url' => $report->reporter->profile_image_url,
                ] : null,
                'reviewer' => $report->reviewer ? [
                    'id' => $report->reviewer->id,
                    'name' => $this->fullName($report->reviewer),
                ] : null,
                'created_at_formatted' => $report->created_at?->format('M d, Y h:i A'),
                'created_at_human' => $report->created_at?->diffForHumans(),
            ])->values(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeComment(Comment|Reply $item): array
    {
        $author = $item->user;
        $industry = $item->industry;
        $isCompany = $item->industry_id !== null && $industry instanceof Industry;
        $replyTo = $item instanceof Reply ? $item->replyToUser : null;

        return [
            'id' => $item->id,
            'kind' => $item instanceof Reply ? 'reply' : 'comment',
            'body' => $item instanceof Reply ? $item->reply : $item->comment,
            'image_url' => $item->image_url,
            'like_count' => (int) ($item->like_count ?? 0),
            'author' => [
                'id' => $isCompany ? $industry->id : $author?->id,
                'name' => $isCompany ? $industry->name : ($author instanceof User ? $this->fullName($author) : 'Deleted user'),
                'username' => $isCompany ? $industry->slug : $author?->username,
                'profile_image_url' => $isCompany ? $this->publicUrl($industry->logo) : $author?->profile_image_url,
                // The person who wrote it, even when posting as a company page.
                'user_id' => $author?->id,
                'is_company' => $isCompany,
            ],
            'reply_to_user' => $replyTo instanceof User ? [
                'id' => $replyTo->id,
                'name' => $this->fullName($replyTo),
                'username' => $replyTo->username,
            ] : null,
            'created_at_formatted' => $item->created_at?->format('M d, Y h:i A'),
            'created_at_human' => $item->created_at?->diffForHumans(),
        ];
    }

    private function fullName(User $user): string
    {
        $name = trim(($user->first_name ?? '').' '.($user->last_name ?? ''));

        return $name !== '' ? $name : ($user->username ?? 'User #'.$user->id);
    }

    private function publicUrl(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        return Str::startsWith($path, ['http://', 'https://']) ? $path : asset('storage/'.ltrim($path, '/'));
    }
}
