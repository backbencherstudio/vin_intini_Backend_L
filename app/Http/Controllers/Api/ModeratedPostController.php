<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ModerationAppeal;
use App\Models\Post;
use App\Models\PostMedia;
use App\Models\User;
use App\Services\Safety\AdminModerationAlertService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Lets an author see their own posts that Trust & Safety has hidden.
 *
 * Hidden posts are invisible everywhere else on the platform, so this is the
 * only place the author can review the exact content and the reason given.
 */
class ModeratedPostController extends Controller
{
    public function __construct(
        protected AdminModerationAlertService $adminAlerts,
    ) {}

    /**
     * List the authenticated user's hidden posts, most recently hidden first.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 10), 1), 50);

        $posts = $this->ownHiddenPosts($request)
            ->latest('hidden_at')
            ->latest('id')
            ->paginate($perPage);

        return response()->json([
            'success' => true,
            'message' => 'Hidden posts retrieved successfully.',
            'data' => $posts->getCollection()->map(fn (Post $post): array => $this->serialize($post))->values(),
            'pagination' => [
                'current_page' => $posts->currentPage(),
                'per_page' => $posts->perPage(),
                'total' => $posts->total(),
                'last_page' => $posts->lastPage(),
            ],
        ]);
    }

    /**
     * Show one of the authenticated user's hidden posts.
     */
    public function show(Request $request, int $id): JsonResponse
    {
        $post = $this->ownHiddenPosts($request)->find($id);

        if (! $post instanceof Post) {
            return response()->json([
                'success' => false,
                'message' => 'This post is not hidden or no longer exists.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'Hidden post retrieved successfully.',
            'data' => $this->serialize($post),
        ]);
    }

    /**
     * Ask Trust & Safety to review the decision to hide one of my posts.
     * One appeal per takedown; a second one needs the post to be hidden again.
     */
    public function appeal(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'message' => ['required', 'string', 'min:10', 'max:1000'],
        ], [
            'message.min' => 'Please explain in at least 10 characters why this decision should be reviewed.',
        ]);

        $post = $this->ownHiddenPosts($request)->find($id);
        if (! $post instanceof Post) {
            return response()->json([
                'success' => false,
                'message' => 'This post is not hidden or no longer exists.',
            ], 404);
        }

        // Locking the author's row stops a double click from filing two appeals.
        $appeal = DB::transaction(function () use ($request, $post, $validated): ?ModerationAppeal {
            User::query()->whereKey($request->user()->id)->lockForUpdate()->first();

            if ($this->latestAppeal($post) instanceof ModerationAppeal) {
                return null;
            }

            return ModerationAppeal::create([
                'user_id' => $request->user()->id,
                'appealable_type' => ModerationAppeal::TYPE_POST,
                'appealable_id' => $post->id,
                'message' => trim($validated['message']),
                'status' => ModerationAppeal::STATUS_PENDING,
            ]);
        });

        if (! $appeal instanceof ModerationAppeal) {
            return response()->json([
                'success' => false,
                'message' => 'You have already appealed this decision.',
            ], 422);
        }

        $this->adminAlerts->appealSubmitted($appeal);

        return response()->json([
            'success' => true,
            'message' => 'Appeal submitted. Our Trust & Safety team will review it and let you know.',
            'data' => $this->serializeAppeal($appeal),
        ], 201);
    }

    /**
     * The appeal filed against the current takedown of the post, if any.
     */
    private function latestAppeal(Post $post): ?ModerationAppeal
    {
        return ModerationAppeal::query()
            ->where('appealable_type', ModerationAppeal::TYPE_POST)
            ->where('appealable_id', $post->id)
            ->where('created_at', '>=', $post->hidden_at)
            ->latest('id')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeAppeal(ModerationAppeal $appeal): array
    {
        return [
            'id' => $appeal->id,
            'status' => $appeal->status,
            'message' => $appeal->message,
            'response' => $appeal->isPending() ? null : $appeal->admin_note,
            'submitted_at_formatted' => $appeal->created_at?->format('M d, Y h:i A'),
            'decided_at_formatted' => $appeal->reviewed_at?->format('M d, Y h:i A'),
        ];
    }

    private function ownHiddenPosts(Request $request): Builder
    {
        return Post::withModerated()
            ->where('user_id', $request->user()->id)
            ->whereNotNull('hidden_at')
            ->with(['media', 'industryLink.industry', 'groups']);
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(Post $post): array
    {
        $type = $post->postType();

        return [
            'id' => $post->id,
            'type' => $type,
            'description' => $post->description,
            'visibility' => $post->visibility,
            'media' => $post->media->map(fn (PostMedia $media): array => [
                'id' => $media->id,
                'type' => $media->type,
                'url' => $media->url,
            ])->values(),
            'context_name' => match ($type) {
                'company' => $post->industryLink?->industry?->name,
                'group' => $post->groups->first()?->name,
                default => null,
            },
            'total_like' => (int) $post->total_like,
            'total_comment' => (int) $post->total_comment,
            'hidden_reason' => $post->hidden_reason,
            'hidden_at' => $post->hidden_at?->toIso8601String(),
            'hidden_at_formatted' => $post->hidden_at?->format('M d, Y h:i A'),
            'created_at' => $post->created_at?->toIso8601String(),
            'created_at_formatted' => $post->created_at?->format('M d, Y h:i A'),
            'appeal' => ($appeal = $this->latestAppeal($post)) instanceof ModerationAppeal ? $this->serializeAppeal($appeal) : null,
        ];
    }
}
