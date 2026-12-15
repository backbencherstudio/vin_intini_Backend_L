<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Post;
use App\Models\SavedPost;
use App\Services\Social\PostFeedPresenter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Members save posts to read later: their own, another member's, a group's or an industry's.
 */
class SavedPostController extends Controller
{
    public function __construct(private readonly PostFeedPresenter $presenter) {}

    /**
     * Save a post, or remove it from the saved posts when it is already saved.
     */
    public function toggle(Request $request, int $postId): JsonResponse
    {
        $user = $request->user();

        // Removing always works, even once the member can no longer open the post.
        if (SavedPost::where('user_id', $user->id)->where('post_id', $postId)->delete() > 0) {
            return response()->json([
                'success' => true,
                'message' => 'Post removed from your saved posts.',
                'data' => ['saved' => false],
            ]);
        }

        // Only a post the member may open can be saved.
        if (! Post::query()->visibleTo($user)->whereKey($postId)->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Post not found or access denied',
            ], 404);
        }

        try {
            SavedPost::create(['user_id' => $user->id, 'post_id' => $postId]);
        } catch (UniqueConstraintViolationException) {
            // Saved a moment ago (a double tap): it is saved either way.
        }

        return response()->json([
            'success' => true,
            'message' => 'Post saved.',
            'data' => ['saved' => true],
        ]);
    }

    /**
     * The member's saved posts, most recently saved first. A post they can no longer open
     * (hidden, deleted, or they left its group) is left out.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $perPage = min(max((int) $request->input('per_page', 10), 1), 50);
        $cursor = (int) $request->input('cursor', 0);

        $posts = Post::query()
            ->visibleTo($user)
            ->join('saved_posts', 'saved_posts.post_id', '=', 'posts.id')
            ->where('saved_posts.user_id', $user->id)
            ->when($cursor > 0, fn ($query) => $query->where('saved_posts.id', '<', $cursor))
            ->select('posts.*', 'saved_posts.id as saved_post_id', 'saved_posts.created_at as saved_at')
            ->with(PostFeedPresenter::relations($user))
            ->orderByDesc('saved_posts.id')
            ->limit($perPage + 1)
            ->get();

        $hasMore = $posts->count() > $perPage;
        $posts = $posts->take($perPage);

        $context = $this->presenter->viewerContext($user);
        $this->presenter->primeBadges($posts);
        $savedPostIds = $posts->mapWithKeys(fn (Post $post): array => [(int) $post->id => true])->all();

        $items = $posts
            ->map(function (Post $post) use ($user, $context, $savedPostIds): ?array {
                $card = $this->presenter->present($post, $user, $context, $savedPostIds);

                return $card === null ? null : $card + ['saved_at' => $post->saved_at];
            })
            ->filter()
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'Saved posts fetched successfully',
            'data' => $items,
            'pagination' => [
                'per_page' => $perPage,
                'next_cursor' => $hasMore ? (string) $posts->last()->saved_post_id : null,
                'has_more_pages' => $hasMore,
            ],
        ]);
    }
}
