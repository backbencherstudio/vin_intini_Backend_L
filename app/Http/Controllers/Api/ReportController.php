<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserReport;
use App\Notifications\ReportOutcomeNotification;
use App\Services\Safety\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReportController extends Controller
{
    public function __construct(
        protected ReportService $reportService,
    ) {}

    /**
     * Validation shared by every report endpoint. A free-text explanation is
     * required for "other", otherwise moderators cannot act on the report.
     *
     * @return array<string, mixed>
     */
    public static function reportRules(): array
    {
        return [
            'reason' => ['required', 'string', Rule::in(array_keys(UserReport::REASON_LABELS))],
            'details' => ['nullable', 'required_if:reason,other', 'string', 'max:1000'],
            'conversation_id' => ['nullable', 'integer', 'exists:conversations,id'],
            'industry_conversation_id' => ['nullable', 'integer', 'exists:industry_conversations,id'],
            'also_block' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function reportMessages(): array
    {
        return [
            'details.required_if' => 'Please describe the problem so our team can review it.',
        ];
    }

    /**
     * Submit a unified safety report for any platform entity (post, comment, reply, job, product, publication, user, company, or message).
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reportable_type' => ['required', 'string', Rule::in(UserReport::REPORTABLE_TYPES)],
            'reportable_id' => ['required'],
            ...self::reportRules(),
        ], self::reportMessages());

        $rawId = $validated['reportable_id'];
        if (! is_int($rawId) && ! (is_string($rawId) && trim($rawId) !== '')) {
            return response()->json([
                'success' => false,
                'message' => 'A valid target identifier is required.',
            ], 422);
        }

        $result = $this->reportService->submitReport(
            $request->user(),
            $validated['reportable_type'],
            $rawId,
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
                'reportable_type' => $report->reportable_type,
                'reportable_id' => $report->reportable_id,
                'blocked' => $result['blocked'],
            ],
        ], 201);
    }

    /**
     * The reports the signed-in member filed and where each one stands.
     * Moderator notes and the exact sanction are never shown to the reporter.
     */
    public function mine(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 10), 1), 50);

        $reports = UserReport::query()
            ->where('reporter_id', $request->user()->id)
            ->latest('id')
            ->paginate($perPage);

        $previews = $this->reportService->buildTargetPreviewsForCollection($reports->getCollection());

        return response()->json([
            'success' => true,
            'message' => 'Your reports retrieved successfully.',
            'data' => $reports->getCollection()->map(function (UserReport $report) use ($previews): array {
                $type = $report->reportable_type ?: UserReport::TYPE_USER;

                return [
                    'id' => $report->id,
                    'type' => $type,
                    'type_label' => UserReport::REPORTABLE_LABELS[$type] ?? ucfirst($type),
                    'target_title' => $previews[$report->id]['title'] ?? null,
                    'reason' => $report->reason,
                    'reason_label' => UserReport::REASON_LABELS[$report->reason] ?? ucfirst((string) $report->reason),
                    'details' => $report->details,
                    'state' => $report->isOpen() ? 'in_review' : 'closed',
                    'outcome' => ReportOutcomeNotification::outcomeOf($report),
                    'submitted_at' => $report->created_at?->toIso8601String(),
                    'submitted_at_formatted' => $report->created_at?->format('d M Y, h:i A'),
                    'decided_at_formatted' => $report->isOpen() ? null : $report->reviewed_at?->format('d M Y, h:i A'),
                ];
            })->values(),
            'pagination' => [
                'current_page' => $reports->currentPage(),
                'per_page' => $reports->perPage(),
                'total' => $reports->total(),
                'last_page' => $reports->lastPage(),
            ],
        ]);
    }
}
