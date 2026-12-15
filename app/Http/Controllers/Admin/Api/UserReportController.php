<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Models\IndustryMessage;
use App\Models\Message;
use App\Models\User;
use App\Models\UserBlock;
use App\Models\UserReport;
use App\Services\Safety\ReportResolutionService;
use App\Services\Safety\ReportService;
use App\Services\Security\SecurityAuditService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserReportController extends Controller
{
    /** Shortest reason accepted for removing content or suspending an account. */
    public const MIN_SANCTION_REASON_LENGTH = 5;

    public function __construct(
        protected ReportService $reportService,
        protected ReportResolutionService $reportResolution,
        protected SecurityAuditService $auditService,
    ) {}

    /**
     * List submitted safety reports across all platform entity types with summary metrics and pagination.
     */
    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->input('search', ''));
        $status = strtolower(trim((string) $request->input('status', 'all')));
        $reason = strtolower(trim((string) $request->input('reason', 'all')));
        $reportableType = strtolower(trim((string) $request->input('reportable_type', 'all')));
        $assigned = strtolower(trim((string) $request->input('assigned', 'all')));
        $sort = strtolower(trim((string) $request->input('sort', 'newest')));
        $perPage = min(max($request->integer('per_page', 20), 1), 100);

        $rawTypeCounts = UserReport::query()
            ->select('reportable_type', DB::raw('COUNT(*) as aggregate_count'))
            ->groupBy('reportable_type')
            ->pluck('aggregate_count', 'reportable_type')
            ->all();

        $byType = [];
        foreach (UserReport::REPORTABLE_TYPES as $type) {
            $byType[$type] = (int) ($rawTypeCounts[$type] ?? 0);
        }

        $summary = [
            'total_reports' => UserReport::count(),
            'open_reports' => UserReport::whereIn('status', UserReport::OPEN_STATUSES)->count(),
            'high_priority_open' => UserReport::whereIn('status', UserReport::OPEN_STATUSES)
                ->whereIn('reason', UserReport::HIGH_PRIORITY_REASONS)
                ->count(),
            'pending_reports' => UserReport::where('status', UserReport::STATUS_PENDING)->count(),
            'reviewed_reports' => UserReport::where('status', UserReport::STATUS_REVIEWED)->count(),
            'resolved_reports' => UserReport::where('status', UserReport::STATUS_RESOLVED)->count(),
            'dismissed_reports' => UserReport::where('status', UserReport::STATUS_DISMISSED)->count(),
            'today_reports' => UserReport::whereDate('created_at', Carbon::today())->count(),
            'assigned_to_me_open' => UserReport::whereIn('status', UserReport::OPEN_STATUSES)
                ->where('assigned_to', $request->user()?->id ?? 0)
                ->count(),
            'unassigned_open' => UserReport::whereIn('status', UserReport::OPEN_STATUSES)
                ->whereNull('assigned_to')
                ->count(),
            'by_type' => $byType,
        ];

        $query = UserReport::query()
            ->with([
                'reporter' => fn ($q) => $q->withTrashed(),
                'reportedUser' => fn ($q) => $q->withTrashed(),
                'reviewer' => fn ($q) => $q->withTrashed(),
                'assignee' => fn ($q) => $q->withTrashed(),
            ]);

        if ($assigned === 'me') {
            $query->where('assigned_to', $request->user()?->id ?? 0);
        } elseif ($assigned === 'unassigned') {
            $query->whereNull('assigned_to');
        } elseif (ctype_digit($assigned)) {
            $query->where('assigned_to', (int) $assigned);
        }

        if ($status === 'open') {
            // Everything still awaiting a decision: new and in-review reports.
            $query->whereIn('status', UserReport::OPEN_STATUSES);
        } elseif ($status !== 'all' && in_array($status, UserReport::STATUSES, true)) {
            $query->where('status', $status);
        }

        // newest (default): new reports on top. oldest: longest waiting first.
        // priority: triage order — harassment, hate speech and scams first, then oldest first.
        if ($sort === 'priority') {
            $placeholders = implode(',', array_fill(0, count(UserReport::HIGH_PRIORITY_REASONS), '?'));
            $query->orderByRaw("CASE WHEN reason IN ({$placeholders}) THEN 0 ELSE 1 END", UserReport::HIGH_PRIORITY_REASONS)
                ->oldest('id');
        } elseif ($sort === 'oldest') {
            $query->oldest('id');
        } else {
            $query->latest('id');
        }

        if ($reason !== 'all' && array_key_exists($reason, UserReport::REASON_LABELS)) {
            $query->where('reason', $reason);
        }

        if ($reportableType !== 'all' && in_array($reportableType, UserReport::REPORTABLE_TYPES, true)) {
            $query->where('reportable_type', $reportableType);
        }

        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            $query->where(function (Builder $q) use ($escaped): void {
                $q->where('details', 'like', "%{$escaped}%")
                    ->orWhere('admin_note', 'like', "%{$escaped}%")
                    ->orWhere('reason', 'like', "%{$escaped}%")
                    ->orWhere('reportable_type', 'like', "%{$escaped}%")
                    ->orWhereHas('reporter', fn (Builder $u) => $this->applyUserSearch($u, $escaped))
                    ->orWhereHas('reportedUser', fn (Builder $u) => $this->applyUserSearch($u, $escaped));
            });
        }

        $reports = $query->paginate($perPage);
        $collection = $reports->getCollection();

        $reportedIds = $collection->pluck('reported_user_id')->filter()->unique()->values();
        $reportCountsByUser = $reportedIds->isNotEmpty()
            ? UserReport::whereIn('reported_user_id', $reportedIds)
                ->select('reported_user_id', DB::raw('COUNT(*) as aggregate_count'))
                ->groupBy('reported_user_id')
                ->pluck('aggregate_count', 'reported_user_id')
                ->all()
            : [];

        $targetPairs = $collection
            ->map(fn (UserReport $r): array => [
                'type' => $r->reportable_type ?: UserReport::TYPE_USER,
                'id' => (int) ($r->reportable_id ?? $r->reported_user_id ?? 0),
            ])
            ->filter(fn (array $pair): bool => $pair['id'] > 0)
            ->unique(fn (array $pair): string => $pair['type'].':'.$pair['id'])
            ->values();

        $reportCountsByTarget = [];
        if ($targetPairs->isNotEmpty()) {
            $rows = UserReport::query()
                ->select('reportable_type', 'reportable_id', DB::raw('COUNT(*) as aggregate_count'))
                ->where(function (Builder $q) use ($targetPairs): void {
                    foreach ($targetPairs as $pair) {
                        $q->orWhere(function (Builder $sub) use ($pair): void {
                            $sub->where('reportable_type', $pair['type'])
                                ->where('reportable_id', $pair['id']);
                        });
                    }
                })
                ->groupBy('reportable_type', 'reportable_id')
                ->get();

            foreach ($rows as $row) {
                $reportCountsByTarget[$row->reportable_type.':'.$row->reportable_id] = (int) $row->aggregate_count;
            }
        }

        $reporterIds = $collection->pluck('reporter_id')->filter()->unique()->values();
        $activeBlocks = ($reporterIds->isNotEmpty() && $reportedIds->isNotEmpty())
            ? UserBlock::whereIn('blocker_id', $reporterIds)
                ->whereIn('blocked_id', $reportedIds)
                ->get(['blocker_id', 'blocked_id'])
                ->mapWithKeys(fn (UserBlock $block): array => [
                    $block->blocker_id.':'.$block->blocked_id => true,
                ])
                ->all()
            : [];

        $targetPreviews = $this->reportService->buildTargetPreviewsForCollection($collection);

        $data = $collection->map(function (UserReport $report, int $index) use (
            $reports,
            $reportCountsByUser,
            $reportCountsByTarget,
            $activeBlocks,
            $targetPreviews,
        ): array {
            $slNo = (($reports->currentPage() - 1) * $reports->perPage()) + $index + 1;
            $type = $report->reportable_type ?: UserReport::TYPE_USER;
            $targetId = (int) ($report->reportable_id ?? $report->reported_user_id ?? 0);

            return $this->serializeReport(
                $report,
                $slNo,
                $report->reported_user_id ? (int) ($reportCountsByUser[$report->reported_user_id] ?? 1) : 0,
                $targetId > 0 ? (int) ($reportCountsByTarget[$type.':'.$targetId] ?? 1) : 1,
                $report->reported_user_id
                    ? isset($activeBlocks[$report->reporter_id.':'.$report->reported_user_id])
                    : false,
                $targetPreviews[$report->id] ?? null,
            );
        });

        return response()->json([
            'success' => true,
            'message' => 'Safety reports retrieved successfully.',
            'data' => $data,
            'summary' => $summary,
            'pagination' => [
                'current_page' => $reports->currentPage(),
                'per_page' => $reports->perPage(),
                'total' => $reports->total(),
                'last_page' => $reports->lastPage(),
                'from' => $reports->firstItem(),
                'to' => $reports->lastItem(),
            ],
        ]);
    }

    /**
     * Show detailed report information, target evidence preview, and linked conversation context.
     */
    public function show(int $id): JsonResponse
    {
        $report = UserReport::with([
            'reporter' => fn ($q) => $q->withTrashed(),
            'reportedUser' => fn ($q) => $q->withTrashed(),
            'reviewer' => fn ($q) => $q->withTrashed(),
            'assignee' => fn ($q) => $q->withTrashed(),
            'industryConversation.industry' => fn ($q) => $q->withTrashed(),
        ])->findOrFail($id);

        $totalAgainst = $report->reported_user_id
            ? UserReport::where('reported_user_id', $report->reported_user_id)->count()
            : 0;
        $type = $report->reportable_type ?: UserReport::TYPE_USER;
        $targetId = (int) ($report->reportable_id ?? $report->reported_user_id ?? 0);
        $totalOnTarget = $targetId > 0
            ? UserReport::where('reportable_type', $type)->where('reportable_id', $targetId)->count()
            : 1;
        $isBlocked = $report->reported_user_id
            ? UserBlock::where('blocker_id', $report->reporter_id)
                ->where('blocked_id', $report->reported_user_id)
                ->exists()
            : false;

        $previews = $this->reportService->buildTargetPreviewsForCollection(collect([$report]));

        $payload = $this->serializeReport(
            $report,
            1,
            $totalAgainst,
            $totalOnTarget,
            $isBlocked,
            $previews[$report->id] ?? null,
        );
        $payload['open_related_reports'] = $this->openRelatedReports($report)->count();
        $payload['recent_messages'] = $this->loadConversationContext($report);
        $payload['context_source'] = $report->industry_conversation_id
            ? 'industry_conversation'
            : ($report->conversation_id ? 'conversation' : null);

        return response()->json([
            'success' => true,
            'message' => 'Report details retrieved successfully.',
            'data' => $payload,
        ]);
    }

    /**
     * Update report moderation status, execute content takedown/owner suspension, and record moderator notes.
     */
    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(UserReport::STATUSES)],
            'admin_note' => ['nullable', 'string', 'max:2000'],
            'suspend_user' => ['sometimes', 'boolean'],
            'moderation_action' => ['nullable', 'string', Rule::in(UserReport::MODERATION_ACTIONS)],
        ]);

        $action = $validated['moderation_action'] ?? null;
        if ($action === null) {
            $action = $request->boolean('suspend_user')
                ? UserReport::ACTION_SUSPEND_OWNER
                : UserReport::ACTION_NONE;
        } elseif ($request->boolean('suspend_user') && $action === UserReport::ACTION_REMOVE_CONTENT) {
            $action = UserReport::ACTION_REMOVE_AND_SUSPEND;
        }

        $submittedNote = trim((string) ($validated['admin_note'] ?? ''));

        if ($action !== UserReport::ACTION_NONE) {
            // The note is the reason the owner is given, so a sanction always needs one.
            if (mb_strlen($submittedNote) < self::MIN_SANCTION_REASON_LENGTH) {
                throw ValidationException::withMessages([
                    'admin_note' => 'Write the reason for this decision (at least '.self::MIN_SANCTION_REASON_LENGTH.' characters). It is sent to the owner.',
                ]);
            }

            if ($validated['status'] !== UserReport::STATUS_RESOLVED) {
                throw ValidationException::withMessages([
                    'status' => 'Removing content or suspending an account resolves the report.',
                ]);
            }
        }

        $admin = $request->user();

        // One transaction with the report row locked: a failed takedown or
        // suspension leaves nothing half done, and two moderators deciding the
        // same report at once are handled one after the other.
        $decision = DB::transaction(function () use ($id, $request, $validated, $action, $admin, $submittedNote): array {
            $report = UserReport::with(['reportedUser' => fn ($q) => $q->withTrashed()])
                ->lockForUpdate()
                ->findOrFail($id);

            $wasOpen = $report->isOpen();
            $previousStatus = $report->status;

            // A sanction is a decision: never apply one to a report another moderator already closed.
            if (! $wasOpen && $action !== UserReport::ACTION_NONE) {
                throw ValidationException::withMessages([
                    'status' => 'This report has already been decided.',
                ]);
            }

            $note = $report->admin_note;
            if ($request->exists('admin_note')) {
                $note = $submittedNote !== '' ? $submittedNote : null;
            }

            if ($action !== UserReport::ACTION_NONE) {
                $this->reportService->applyModerationAction($report, $action, $note, $admin);
            }

            // Some takedowns (e.g. hiding a post) already close and announce every open
            // report on the item; re-read so this one isn't announced twice.
            $report->refresh();
            $alreadyAnnounced = $wasOpen && ! $report->isOpen();

            $report->admin_note = $note;
            if ($action !== UserReport::ACTION_NONE) {
                $report->moderation_action = $action;
            }

            $nextStatus = $validated['status'];
            $report->status = $nextStatus;

            if ($nextStatus === UserReport::STATUS_PENDING) {
                $report->reviewed_by = null;
                $report->reviewed_at = null;
            } else {
                $report->reviewed_by = $admin?->id;
                $report->reviewed_at = now();
            }

            $report->save();

            return [
                'report' => $report,
                'previous_status' => $previousStatus,
                'note' => $note,
                'announce' => $wasOpen && ! $report->isOpen() && ! $alreadyAnnounced,
            ];
        });

        /** @var UserReport $report */
        $report = $decision['report'];
        $previousStatus = $decision['previous_status'];
        $note = $decision['note'];

        if ($decision['announce']) {
            $this->reportResolution->notifyReporter($report);
        }

        // Once the content is gone, the other open reports about it are settled by the same decision.
        $relatedResolved = 0;
        if (in_array($action, [UserReport::ACTION_REMOVE_CONTENT, UserReport::ACTION_REMOVE_AND_SUSPEND], true)) {
            $relatedResolved = $this->reportResolution->close(
                $this->openRelatedReports($report),
                UserReport::STATUS_RESOLVED,
                $action,
                $admin,
            );
        }

        $this->auditService->log($admin, 'admin.report.decided', [
            'report_id' => $report->id,
            'reportable_type' => $report->reportable_type,
            'reportable_id' => $report->reportable_id,
            'reported_user_id' => $report->reported_user_id,
            'from_status' => $previousStatus,
            'to_status' => $report->status,
            'moderation_action' => $action,
            'related_resolved' => $relatedResolved,
            'note' => $note,
        ], $action === UserReport::ACTION_NONE ? 'info' : 'warning', $request);

        $report->load([
            'reporter' => fn ($q) => $q->withTrashed(),
            'reportedUser' => fn ($q) => $q->withTrashed(),
            'reviewer' => fn ($q) => $q->withTrashed(),
            'assignee' => fn ($q) => $q->withTrashed(),
        ]);

        $totalAgainst = $report->reported_user_id
            ? UserReport::where('reported_user_id', $report->reported_user_id)->count()
            : 0;
        $type = $report->reportable_type ?: UserReport::TYPE_USER;
        $targetId = (int) ($report->reportable_id ?? $report->reported_user_id ?? 0);
        $totalOnTarget = $targetId > 0
            ? UserReport::where('reportable_type', $type)->where('reportable_id', $targetId)->count()
            : 1;
        $isBlocked = $report->reported_user_id
            ? UserBlock::where('blocker_id', $report->reporter_id)
                ->where('blocked_id', $report->reported_user_id)
                ->exists()
            : false;

        $previews = $this->reportService->buildTargetPreviewsForCollection(collect([$report]));

        $responseMessage = match ($action) {
            UserReport::ACTION_REMOVE_AND_SUSPEND => 'Content removed and owner account suspended successfully.',
            UserReport::ACTION_REMOVE_CONTENT => 'Reported content removed and report updated successfully.',
            UserReport::ACTION_SUSPEND_OWNER => 'Report resolved and user suspended successfully.',
            default => 'Report status updated successfully.',
        };

        if ($relatedResolved > 0) {
            $responseMessage .= " {$relatedResolved} other open report".($relatedResolved === 1 ? ' on this item was' : 's on this item were').' closed too.';
        }

        return response()->json([
            'success' => true,
            'message' => $responseMessage,
            'related_resolved' => $relatedResolved,
            'data' => $this->serializeReport(
                $report,
                1,
                $totalAgainst,
                $totalOnTarget,
                $isBlocked,
                $previews[$report->id] ?? null,
            ),
        ]);
    }

    /**
     * Save or update the internal moderator note for a report.
     */
    public function updateNote(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'admin_note' => ['nullable', 'string', 'max:2000'],
        ]);

        $report = UserReport::findOrFail($id);
        $note = trim((string) ($validated['admin_note'] ?? ''));
        $report->admin_note = $note !== '' ? $note : null;
        $report->save();

        return response()->json([
            'success' => true,
            'message' => 'Moderation note saved successfully.',
            'data' => [
                'id' => $report->id,
                'admin_note' => $report->admin_note,
            ],
        ]);
    }

    /**
     * Remove a report from the queue. It is archived (soft deleted), not
     * erased, so the moderation history stays auditable.
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $report = UserReport::findOrFail($id);

        // Archiving is housekeeping, not a decision: the reporter is owed an outcome first.
        if ($report->isOpen()) {
            throw ValidationException::withMessages([
                'report' => 'Resolve or dismiss this report before archiving it.',
            ]);
        }

        $report->delete();

        $this->auditService->log($request->user(), 'admin.report.archived', [
            'report_id' => $report->id,
            'status' => $report->status,
            'reportable_type' => $report->reportable_type,
            'reportable_id' => $report->reportable_id,
        ], 'warning', $request);

        return response()->json([
            'success' => true,
            'message' => 'Report removed from the queue. It is kept in the moderation archive.',
        ]);
    }

    /**
     * Admins a report can be assigned to.
     */
    public function moderators(Request $request): JsonResponse
    {
        $moderators = User::query()
            ->whereHas('roles', fn (Builder $q) => $q->where('name', 'admin'))
            ->orderBy('first_name')
            ->get(['id', 'first_name', 'last_name', 'email', 'profile_image'])
            ->map(fn (User $user): array => [
                'id' => $user->id,
                'name' => trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: (string) $user->email,
                'email' => $user->email,
                'profile_image_url' => $user->profile_image_url,
            ])
            ->values();

        return response()->json([
            'success' => true,
            'message' => 'Moderators retrieved successfully.',
            'data' => $moderators,
            'current_moderator_id' => $request->user()?->id,
        ]);
    }

    /**
     * Give one report to a moderator (or take it back with a null assignee).
     */
    public function assign(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'assignee_id' => ['present', 'nullable', 'integer'],
        ]);

        $report = UserReport::findOrFail($id);
        $assigneeId = $this->validAssigneeId($validated['assignee_id'] ?? null);

        $report->forceFill([
            'assigned_to' => $assigneeId,
            'assigned_at' => $assigneeId !== null ? now() : null,
        ])->save();

        $this->auditService->log($request->user(), 'admin.report.assigned', [
            'report_ids' => [$report->id],
            'assignee_id' => $assigneeId,
        ], 'info', $request);

        $report->load(['assignee' => fn ($q) => $q->withTrashed()]);

        return response()->json([
            'success' => true,
            'message' => $assigneeId !== null ? 'Report assigned.' : 'Report unassigned.',
            'data' => [
                'id' => $report->id,
                'assignee' => $report->assignee ? [
                    'id' => $report->assignee->id,
                    'name' => trim(($report->assignee->first_name ?? '').' '.($report->assignee->last_name ?? '')) ?: ($report->assignee->email ?? 'Moderator'),
                    'profile_image_url' => $report->assignee->profile_image_url,
                ] : null,
                'assigned_at' => $report->assigned_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * Settle or assign many reports at once. Bulk decisions never remove
     * content or suspend anyone — those need a look at each item — so only
     * "resolved, no action" and "dismissed" are offered, and every reporter
     * is still told the outcome.
     */
    public function bulk(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer', 'distinct'],
            'action' => ['required', 'string', Rule::in(['resolve', 'dismiss', 'assign'])],
            'assignee_id' => ['required_if:action,assign', 'nullable', 'integer'],
            'admin_note' => ['nullable', 'string', 'max:2000'],
        ]);

        $admin = $request->user();
        $ids = array_map('intval', $validated['ids']);
        $query = UserReport::query()->whereKey($ids);

        if ($validated['action'] === 'assign') {
            $assigneeId = $this->validAssigneeId($validated['assignee_id'] ?? null);
            $updated = (clone $query)->update([
                'assigned_to' => $assigneeId,
                'assigned_at' => $assigneeId !== null ? now() : null,
                'updated_at' => now(),
            ]);

            $this->auditService->log($admin, 'admin.report.assigned', [
                'report_ids' => $ids,
                'assignee_id' => $assigneeId,
            ], 'info', $request);

            return response()->json([
                'success' => true,
                'message' => $updated.' '.($updated === 1 ? 'report' : 'reports').($assigneeId !== null ? ' assigned.' : ' unassigned.'),
                'updated' => $updated,
                'skipped' => count($ids) - $updated,
            ]);
        }

        $status = $validated['action'] === 'dismiss' ? UserReport::STATUS_DISMISSED : UserReport::STATUS_RESOLVED;
        $closed = $this->reportResolution->close($query, $status, UserReport::ACTION_NONE, $admin, $validated['admin_note'] ?? null);

        $this->auditService->log($admin, 'admin.report.bulk_decided', [
            'report_ids' => $ids,
            'to_status' => $status,
            'closed' => $closed,
            'note' => $validated['admin_note'] ?? null,
        ], 'info', $request);

        $skipped = count($ids) - $closed;
        $message = $closed.' '.($closed === 1 ? 'report' : 'reports').' '.($status === UserReport::STATUS_DISMISSED ? 'dismissed' : 'resolved').'.';
        if ($skipped > 0) {
            $message .= " {$skipped} already decided ".($skipped === 1 ? 'report was' : 'reports were').' left unchanged.';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'updated' => $closed,
            'skipped' => $skipped,
        ]);
    }

    /**
     * Only admins can own a report; anything else is a validation error.
     */
    private function validAssigneeId(mixed $assigneeId): ?int
    {
        if ($assigneeId === null || $assigneeId === '') {
            return null;
        }

        $isAdmin = User::whereKey((int) $assigneeId)
            ->whereHas('roles', fn (Builder $q) => $q->where('name', 'admin'))
            ->exists();

        if (! $isAdmin) {
            throw ValidationException::withMessages([
                'assignee_id' => 'Reports can only be assigned to an administrator.',
            ]);
        }

        return (int) $assigneeId;
    }

    /**
     * Other reports about the same item that are still waiting for a decision.
     *
     * @return Builder<UserReport>
     */
    private function openRelatedReports(UserReport $report): Builder
    {
        $type = $report->reportable_type ?: UserReport::TYPE_USER;
        $targetId = (int) ($report->reportable_id ?? $report->reported_user_id ?? 0);

        return UserReport::query()
            ->whereKeyNot($report->id)
            ->where('reportable_type', $type)
            ->where('reportable_id', $targetId > 0 ? $targetId : -1)
            ->whereIn('status', UserReport::OPEN_STATUSES);
    }

    private function applyUserSearch(Builder $query, string $escaped): void
    {
        $query->where('first_name', 'like', "%{$escaped}%")
            ->orWhere('last_name', 'like', "%{$escaped}%")
            ->orWhere('email', 'like', "%{$escaped}%")
            ->orWhere('username', 'like', "%{$escaped}%")
            ->orWhereRaw("CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, '')) LIKE ?", ["%{$escaped}%"]);
    }

    /**
     * @param  array<string, mixed>|null  $targetPreview
     * @return array<string, mixed>
     */
    private function serializeReport(
        UserReport $report,
        int $slNo,
        int $totalReportsAgainst,
        int $totalReportsOnTarget,
        bool $isBlockedByReporter,
        ?array $targetPreview = null,
    ): array {
        $reporter = $report->reporter;
        $reported = $report->reportedUser;
        $reviewer = $report->reviewer;
        $type = $report->reportable_type ?: UserReport::TYPE_USER;

        return [
            'sl_no' => $slNo,
            'id' => $report->id,
            'reportable_type' => $type,
            'reportable_label' => UserReport::REPORTABLE_LABELS[$type] ?? ucfirst($type),
            'reportable_id' => $report->reportable_id ?? $report->reported_user_id,
            'reason' => $report->reason,
            'reason_label' => UserReport::REASON_LABELS[$report->reason] ?? ucfirst($report->reason),
            'is_high_priority' => $report->isHighPriority(),
            'details' => $report->details,
            'status' => $report->status ?: UserReport::STATUS_PENDING,
            'moderation_action' => $report->moderation_action,
            'admin_note' => $report->admin_note,
            'conversation_id' => $report->conversation_id,
            'industry_conversation_id' => $report->industry_conversation_id,
            'is_blocked_by_reporter' => $isBlockedByReporter,
            'total_reports_against' => $totalReportsAgainst,
            'total_reports_on_target' => $totalReportsOnTarget,
            'target_preview' => $targetPreview,
            'reporter' => $reporter ? [
                'id' => $reporter->id,
                'name' => trim(($reporter->first_name ?? '').' '.($reporter->last_name ?? '')),
                'username' => $reporter->username,
                'email' => $reporter->email,
                'profile_image_url' => $reporter->profile_image_url,
            ] : null,
            'reported_user' => $reported ? [
                'id' => $reported->id,
                'name' => trim(($reported->first_name ?? '').' '.($reported->last_name ?? '')),
                'username' => $reported->username,
                'email' => $reported->email,
                'profile_image_url' => $reported->profile_image_url,
                'is_suspended' => (bool) $reported->is_suspended,
                'is_deleted' => method_exists($reported, 'trashed') ? $reported->trashed() : false,
            ] : null,
            'reviewer' => $reviewer ? [
                'id' => $reviewer->id,
                'name' => trim(($reviewer->first_name ?? '').' '.($reviewer->last_name ?? '')),
            ] : null,
            'assignee' => $report->assignee ? [
                'id' => $report->assignee->id,
                'name' => trim(($report->assignee->first_name ?? '').' '.($report->assignee->last_name ?? '')) ?: ($report->assignee->email ?? 'Moderator'),
                'profile_image_url' => $report->assignee->profile_image_url,
            ] : null,
            'assigned_at' => $report->assigned_at?->toIso8601String(),
            'reviewed_at' => $report->reviewed_at?->toIso8601String(),
            'reviewed_at_formatted' => $report->reviewed_at?->format('M d, Y h:i A'),
            'created_at' => $report->created_at?->toIso8601String(),
            'created_at_formatted' => $report->created_at?->format('M d, Y h:i A'),
            'created_at_human' => $report->created_at?->diffForHumans(),
        ];
    }

    /**
     * Load the latest messages around the reported conversation for moderation review.
     *
     * @return list<array<string, mixed>>
     */
    private function loadConversationContext(UserReport $report): array
    {
        if ($report->industry_conversation_id) {
            $industryName = $report->industryConversation?->industry?->name ?? 'Company';

            return IndustryMessage::with(['sender' => fn ($q) => $q->withTrashed()])
                ->where('industry_conversation_id', $report->industry_conversation_id)
                ->orderByDesc('id')
                ->limit(15)
                ->get()
                ->reverse()
                ->values()
                ->map(function (IndustryMessage $msg) use ($report, $industryName): array {
                    $senderName = $msg->sender_type === 'industry'
                        ? $industryName
                        : trim(($msg->sender?->first_name ?? '').' '.($msg->sender?->last_name ?? ''));

                    return [
                        'id' => $msg->id,
                        'sender_id' => $msg->sender_id,
                        'sender_name' => $senderName !== '' ? $senderName : 'User',
                        'is_reported_user' => (int) $msg->sender_id === (int) $report->reported_user_id,
                        'is_reported_message' => $report->reportable_type === UserReport::TYPE_INDUSTRY_MESSAGE
                            && (int) $msg->id === (int) $report->reportable_id,
                        'type' => $msg->display_type,
                        'message' => $msg->message,
                        'file_name' => $msg->file_name,
                        'created_at_formatted' => $msg->created_at?->format('M d, h:i A'),
                    ];
                })
                ->all();
        }

        if ($report->conversation_id) {
            return Message::with(['sender' => fn ($q) => $q->withTrashed()])
                ->where('conversation_id', $report->conversation_id)
                ->orderByDesc('id')
                ->limit(15)
                ->get()
                ->reverse()
                ->values()
                ->map(function (Message $msg) use ($report): array {
                    $senderName = trim(($msg->sender?->first_name ?? '').' '.($msg->sender?->last_name ?? ''));

                    return [
                        'id' => $msg->id,
                        'sender_id' => $msg->sender_id,
                        'sender_name' => $senderName !== '' ? $senderName : 'User',
                        'is_reported_user' => (int) $msg->sender_id === (int) $report->reported_user_id,
                        'is_reported_message' => $report->reportable_type === UserReport::TYPE_MESSAGE
                            && (int) $msg->id === (int) $report->reportable_id,
                        'type' => $msg->display_type,
                        'message' => $msg->message,
                        'file_name' => $msg->file_name,
                        'created_at_formatted' => $msg->created_at?->format('M d, h:i A'),
                    ];
                })
                ->all();
        }

        return [];
    }
}
