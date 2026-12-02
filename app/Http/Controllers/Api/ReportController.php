<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserReport;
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
     * Submit a unified safety report for any platform entity (post, job, product, publication, user, company, or message).
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reportable_type' => ['required', 'string', Rule::in(UserReport::REPORTABLE_TYPES)],
            'reportable_id' => ['required'],
            'reason' => ['required', 'string', Rule::in(array_keys(UserReport::REASON_LABELS))],
            'details' => ['nullable', 'string', 'max:1000'],
            'conversation_id' => ['nullable', 'integer', 'exists:conversations,id'],
            'industry_conversation_id' => ['nullable', 'integer', 'exists:industry_conversations,id'],
            'also_block' => ['sometimes', 'boolean'],
        ]);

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
}
