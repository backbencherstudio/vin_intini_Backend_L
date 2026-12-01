<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Events\UserBlockUpdated;
use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\IndustryConversation;
use App\Models\User;
use App\Models\UserBlock;
use App\Models\UserReport;
use App\Services\Messaging\MessageSupportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UserSafetyController extends Controller
{
    public function __construct(
        protected MessageSupportService $support,
    ) {}

    /**
     * List users blocked by the authenticated user.
     */
    public function blockedUsers(Request $request): JsonResponse
    {
        $currentUser = $request->user();

        $blocks = UserBlock::query()
            ->where('blocker_id', $currentUser->id)
            ->with('blocked:id,first_name,last_name,title,profile_image')
            ->orderByDesc('created_at')
            ->get()
            ->map(function (UserBlock $block): ?array {
                $user = $block->blocked;
                if (! $user instanceof User) {
                    return null;
                }

                return [
                    'id' => $user->id,
                    'name' => trim(($user->first_name ?? '').' '.($user->last_name ?? '')),
                    'title' => $user->title,
                    'profile_image_url' => $user->profile_image_url,
                    'blocked_at' => $block->created_at?->toISOString(),
                ];
            })
            ->filter()
            ->values();

        return response()->json([
            'success' => true,
            'data' => $blocks,
        ]);
    }

    /**
     * Block a user so neither party can message the other.
     */
    public function blockUser(Request $request, User $user): JsonResponse
    {
        $currentUser = $request->user();

        if ($currentUser->id === $user->id) {
            return response()->json(['success' => false, 'message' => 'Cannot block yourself.'], 422);
        }

        UserBlock::firstOrCreate([
            'blocker_id' => $currentUser->id,
            'blocked_id' => $user->id,
        ]);

        $this->broadcastBlockStatus($currentUser->id, $user->id);

        return response()->json([
            'success' => true,
            'message' => 'User blocked successfully.',
            'is_blocked' => true,
        ]);
    }

    /**
     * Unblock a previously blocked user.
     */
    public function unblockUser(Request $request, User $user): JsonResponse
    {
        $currentUser = $request->user();

        UserBlock::where('blocker_id', $currentUser->id)
            ->where('blocked_id', $user->id)
            ->delete();

        $this->broadcastBlockStatus($currentUser->id, $user->id);

        return response()->json([
            'success' => true,
            'message' => 'User unblocked successfully.',
            'is_blocked' => false,
        ]);
    }

    /**
     * Report a user (optionally linked to a conversation) and optionally block them.
     */
    public function reportUser(Request $request, User $user): JsonResponse
    {
        $currentUser = $request->user();

        if ($currentUser->id === $user->id) {
            return response()->json(['success' => false, 'message' => 'Cannot report yourself.'], 422);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'in:spam,harassment,inappropriate,scam,impersonation,other'],
            'details' => ['nullable', 'string', 'max:2000'],
            'conversation_id' => ['nullable', 'integer'],
            'industry_conversation_id' => ['nullable', 'integer'],
            'also_block' => ['sometimes', 'boolean'],
        ]);

        $conversationId = $validated['conversation_id'] ?? null;
        if ($conversationId !== null && ! Conversation::where('id', $conversationId)->forUser($currentUser->id)->exists()) {
            return response()->json(['success' => false, 'message' => 'Conversation not found.'], 404);
        }

        $industryConversationId = $validated['industry_conversation_id'] ?? null;
        if ($industryConversationId !== null) {
            $conv = IndustryConversation::with('industry')->find($industryConversationId);
            $isParticipant = $conv && ((int) $conv->user_id === $currentUser->id || (int) $conv->industry?->created_by === $currentUser->id);
            if (! $isParticipant) {
                return response()->json(['success' => false, 'message' => 'Industry conversation not found.'], 404);
            }
        }

        $report = UserReport::create([
            'reporter_id' => $currentUser->id,
            'reported_user_id' => $user->id,
            'conversation_id' => $conversationId,
            'industry_conversation_id' => $industryConversationId,
            'reason' => $validated['reason'],
            'details' => $validated['details'] ?? null,
            'status' => 'pending',
        ]);

        if ($request->boolean('also_block')) {
            UserBlock::firstOrCreate([
                'blocker_id' => $currentUser->id,
                'blocked_id' => $user->id,
            ]);

            $this->broadcastBlockStatus($currentUser->id, $user->id);
        }

        return response()->json([
            'success' => true,
            'message' => 'Report submitted. Our moderation team will review it shortly.',
            'data' => [
                'id' => $report->id,
                'status' => $report->status,
            ],
        ], 201);
    }

    /**
     * Broadcast updated block state to both users using per-recipient privacy-safe payloads.
     */
    private function broadcastBlockStatus(int $actorId, int $targetId): void
    {
        $isBlockedBetween = $this->support->isBlockedBetween($actorId, $targetId);
        $actorBlockedTarget = UserBlock::where('blocker_id', $actorId)->where('blocked_id', $targetId)->exists();
        $targetBlockedActor = UserBlock::where('blocker_id', $targetId)->where('blocked_id', $actorId)->exists();

        event(new UserBlockUpdated($actorId, $targetId, $isBlockedBetween, $actorBlockedTarget));
        event(new UserBlockUpdated($targetId, $actorId, $isBlockedBetween, $targetBlockedActor));
    }
}
