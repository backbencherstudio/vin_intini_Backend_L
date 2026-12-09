<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Post;
use App\Models\PostMedia;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lets an author see their own posts that Trust & Safety has hidden.
 *
 * Hidden posts are invisible everywhere else on the platform, so this is the
 * only place the author can review the exact content and the reason given.
 */
class ModeratedPostController extends Controller
{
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
        ];
    }
}
