<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Industry\IndustryDashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

class IndustryDashboardController extends Controller
{
    public function __construct(
        protected IndustryDashboardService $dashboardService
    ) {}

    /**
     * Get recruiter dashboard composite data.
     */
    public function index(Request $request): JsonResponse
    {
        $user = auth('api')->user() ?? $request->user();

        if (! $user) {
            return $this->unauthorized();
        }

        $industryId = $this->industryIdFor($user, $request);

        if (! $industryId) {
            return $this->noCompany();
        }

        $chartRange = $request->query('period', $request->query('filter', $request->query('chart_range', $request->query('range', 'weekly'))));

        $data = $this->dashboardService->getRecruiterDashboard($user, $industryId, (string) $chartRange);

        return response()->json([
            'success' => true,
            'message' => 'Recruiter dashboard data retrieved successfully.',
            'data' => $data,
        ]);
    }

    /**
     * The company's full activity feed, paginated (the dashboard shows only the latest three).
     */
    public function activityFeed(Request $request): JsonResponse
    {
        $user = auth('api')->user() ?? $request->user();

        if (! $user) {
            return $this->unauthorized();
        }

        $industryId = $this->industryIdFor($user, $request);

        if (! $industryId) {
            return $this->noCompany();
        }

        $perPage = min(max($request->integer('per_page', 20), 1), 50);
        $page = $this->dashboardService->activityQuery($user, $industryId)->paginate($perPage);

        return response()->json([
            'success' => true,
            'message' => 'Activity feed retrieved successfully.',
            'data' => $page->getCollection()
                ->map(fn (DatabaseNotification $n): array => $this->dashboardService->formatActivity($n))
                ->values(),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    private function industryIdFor(User $user, Request $request): ?int
    {
        $isAdmin = method_exists($user, 'hasRole') && ($user->hasRole('admin') || $user->hasRole('super-admin'));

        $industryId = $user->industry?->id ?? $user->company_id;

        if ($isAdmin && $request->filled('industry_id')) {
            $industryId = $request->integer('industry_id');
        }

        return $industryId ? (int) $industryId : null;
    }

    private function unauthorized(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Unauthorized.',
        ], 401);
    }

    private function noCompany(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Your account is not associated with any company profile. Please create a company profile first.',
        ], 422);
    }
}
