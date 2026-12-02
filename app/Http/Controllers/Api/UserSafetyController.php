<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserBlock;
use App\Models\UserReport;
use App\Services\Safety\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserSafetyController extends Controller
{
    public function __construct(
        protected ReportService $reportService,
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

        $this->reportService->broadcastBlockStatus($currentUser->id, $user->id);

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

        $this->reportService->broadcastBlockStatus($currentUser->id, $user->id);

        return response()->json([
            'success' => true,
            'message' => 'User unblocked successfully.',
            'is_blocked' => false,
        ]);
    }

    /**
     * Report a user for abuse, spam, or policy violation via the unified reporting service.
     */
    public function reportUser(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', Rule::in(array_keys(UserReport::REASON_LABELS))],
            'details' => ['nullable', 'string', 'max:1000'],
            'conversation_id' => ['nullable', 'integer', 'exists:conversations,id'],
            'industry_conversation_id' => ['nullable', 'integer', 'exists:industry_conversations,id'],
            'also_block' => ['sometimes', 'boolean'],
        ]);

        $result = $this->reportService->submitReport(
            $request->user(),
            UserReport::TYPE_USER,
            $user->id,
            $validated,
        );

        /** @var UserReport $report */
        $report = $result['report'];

        return response()->json([
            'success' => true,
            'message' => $result['blocked']
                ? 'Report submitted and user blocked. Thank you for keeping Mind Unite safe.'
                : 'Report submitted. Thank you for helping keep Mind Unite safe.',
            'data' => [
                'report_id' => $report->id,
                'blocked' => $result['blocked'],
            ],
        ], 201);
    }
}
