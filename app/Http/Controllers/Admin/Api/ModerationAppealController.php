<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Models\ModerationAppeal;
use App\Models\Post;
use App\Models\User;
use App\Notifications\AppealDecidedNotification;
use App\Services\Security\SecurityAuditService;
use App\Services\Social\PostModerationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Admin review of member appeals against moderation decisions. Approving an
 * appeal reverses the takedown; either way the member is told the outcome.
 */
class ModerationAppealController extends Controller
{
    private const STATUSES = ['pending', 'approved', 'rejected', 'all'];

    public function __construct(
        protected PostModerationService $postModeration,
        protected SecurityAuditService $auditService,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $status = (string) $request->input('status', ModerationAppeal::STATUS_PENDING);
        $status = in_array($status, self::STATUSES, true) ? $status : ModerationAppeal::STATUS_PENDING;
        $perPage = min(max($request->integer('per_page', 20), 1), 100);

        $appeals = ModerationAppeal::query()
            ->with(['user' => fn ($q) => $q->withTrashed(), 'reviewer' => fn ($q) => $q->withTrashed()])
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            // Pending appeals are a queue (oldest first); decided ones read newest first.
            ->when($status === ModerationAppeal::STATUS_PENDING, fn ($q) => $q->oldest('id'), fn ($q) => $q->latest('id'))
            ->paginate($perPage);

        $posts = Post::withModerated()
            ->whereIn('id', $appeals->getCollection()->where('appealable_type', ModerationAppeal::TYPE_POST)->pluck('appealable_id'))
            ->get()
            ->keyBy('id');

        return response()->json([
            'success' => true,
            'message' => 'Appeals retrieved successfully.',
            'summary' => [
                'pending' => ModerationAppeal::where('status', ModerationAppeal::STATUS_PENDING)->count(),
                'approved' => ModerationAppeal::where('status', ModerationAppeal::STATUS_APPROVED)->count(),
                'rejected' => ModerationAppeal::where('status', ModerationAppeal::STATUS_REJECTED)->count(),
            ],
            'data' => $appeals->getCollection()->map(fn (ModerationAppeal $appeal): array => $this->serialize($appeal, $posts->get($appeal->appealable_id)))->values(),
            'pagination' => [
                'current_page' => $appeals->currentPage(),
                'per_page' => $appeals->perPage(),
                'total' => $appeals->total(),
                'last_page' => $appeals->lastPage(),
            ],
        ]);
    }

    public function decide(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            // A rejected member is always told why the post stays hidden.
            'note' => ['nullable', 'required_if:decision,reject', 'string', 'min:5', 'max:1000'],
        ], [
            'note.required_if' => 'Tell the member why the post stays hidden.',
        ]);

        /** @var User $admin */
        $admin = $request->user();
        $approved = $validated['decision'] === 'approve';
        $note = trim((string) ($validated['note'] ?? '')) ?: null;

        // The appeal row is locked so two moderators cannot decide it at once.
        $result = DB::transaction(function () use ($id, $approved, $note, $admin): ?array {
            $appeal = ModerationAppeal::query()->lockForUpdate()->findOrFail($id);
            if (! $appeal->isPending()) {
                return null;
            }

            $post = Post::withModerated()->with('industryLink')->find($appeal->appealable_id);

            if ($approved && $post instanceof Post) {
                // The appeal notification below already tells the author; avoid a duplicate.
                $this->postModeration->restore($post, $admin, notifyAuthor: false);
            }

            $appeal->forceFill([
                'status' => $approved ? ModerationAppeal::STATUS_APPROVED : ModerationAppeal::STATUS_REJECTED,
                'admin_note' => $note,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
            ])->save();

            return ['appeal' => $appeal, 'post' => $post];
        });

        if ($result === null) {
            return response()->json([
                'success' => false,
                'message' => 'This appeal has already been decided.',
            ], 422);
        }

        /** @var ModerationAppeal $appeal */
        $appeal = $result['appeal'];
        $post = $result['post'];

        $this->auditService->log($admin, 'admin.appeal.decided', [
            'appeal_id' => $appeal->id,
            'post_id' => $appeal->appealable_id,
            'decision' => $validated['decision'],
            'note' => $note,
        ], 'info', $request);

        $member = User::find($appeal->user_id);
        if ($member instanceof User) {
            try {
                $member->notify(new AppealDecidedNotification($appeal->id, (int) $appeal->appealable_id, $approved, $note));
            } catch (\Throwable $e) {
                Log::warning('Failed to notify member about appeal decision.', ['appeal_id' => $appeal->id, 'error' => $e->getMessage()]);
            }
        }

        return response()->json([
            'success' => true,
            'message' => $approved ? 'Appeal approved — the post is visible again.' : 'Appeal rejected — the post stays hidden.',
            'data' => $this->serialize($appeal->fresh(['user', 'reviewer']), $post?->fresh()),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function serialize(ModerationAppeal $appeal, ?Post $post): array
    {
        $member = $appeal->user;

        return [
            'id' => $appeal->id,
            'status' => $appeal->status,
            'message' => $appeal->message,
            'admin_note' => $appeal->admin_note,
            'submitted_at_formatted' => $appeal->created_at?->format('d M Y, h:i A'),
            'decided_at_formatted' => $appeal->reviewed_at?->format('d M Y, h:i A'),
            'reviewer' => $appeal->reviewer ? trim($appeal->reviewer->first_name.' '.$appeal->reviewer->last_name) : null,
            'member' => $member ? [
                'id' => $member->id,
                'name' => trim($member->first_name.' '.$member->last_name) ?: $member->email,
                'email' => $member->email,
                'profile_image_url' => $member->profile_image_url,
                'is_suspended' => (bool) $member->is_suspended,
                'is_deleted' => $member->trashed(),
            ] : null,
            'post' => $post ? [
                'id' => $post->id,
                'excerpt' => Str::limit($post->plainTextExcerpt(200), 200),
                'is_hidden' => $post->isHidden(),
                'hidden_reason' => $post->hidden_reason,
                'hidden_at_formatted' => $post->hidden_at?->format('d M Y, h:i A'),
            ] : null,
        ];
    }
}
