<?php

namespace App\Http\Controllers\Api;

use App\Enums\IndustryJobPostStatus;
use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Industry;
use App\Models\IndustryJobApplication;
use App\Models\IndustryJobPost;
use App\Models\IndustryJobPostLike;
use App\Models\IndustryJobPostSave;
use App\Models\State;
use App\Models\UserJobPreference;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class JobsFeedController extends Controller
{
    /**
     * Job feed er paginated list (Date check soho)
     */
    public function jobsFeed(Request $request): JsonResponse
    {
        $currentUser = auth('api')->user();

        $limit = min($request->integer('limit', 10), 100);

        $today = Carbon::today()->toDateString();

        // JIT auto-sync: Automatically update past-deadline published jobs to expired in DB
        // Cached hourly so concurrent high-traffic GET requests never produce database write-lock storms
        Cache::remember('industry_jobs_expired_sync_'.$today, 3600, function () use ($today): true {
            IndustryJobPost::where('status', IndustryJobPostStatus::PUBLISHED)
                ->whereNotNull('announcement_end_date')
                ->where('announcement_end_date', '<', $today)
                ->update(['status' => IndustryJobPostStatus::EXPIRED]);

            return true;
        });

        // Base Query: Status published and active date check with lightweight column selection
        $query = IndustryJobPost::query()
            ->visibleToMembers()
            ->select([
                'id',
                'job_id',
                'industry_id',
                'created_by',
                'job_title',
                'slug',
                'position',
                'work_mode',
                'employment_type',
                'level',
                'experience',
                'state_id',
                'city_id',
                'salary_min',
                'salary_max',
                'salary_type',
                'employment_offering',
                'network_type',
                'category',
                'sub_category',
                'status',
                'announcement_start_date',
                'announcement_end_date',
                'created_at',
            ])
            ->where('status', IndustryJobPostStatus::PUBLISHED)
            // Start date check: announcement start date <= today (using direct index comparison)
            ->where(function ($q) use ($today): void {
                $q->whereNull('announcement_start_date')
                    ->orWhere('announcement_start_date', '<=', $today);
            })
            // End date check: announcement end date >= today
            ->where(function ($q) use ($today): void {
                $q->whereNull('announcement_end_date')
                    ->orWhere('announcement_end_date', '>=', $today);
            });

        $filterContext = $this->applyFeedFilters($query, $request);
        $stateIds = $filterContext['state_ids'];
        $cityIds = $filterContext['city_ids'];
        $cityNames = $filterContext['city_names'];

        // Filtered total count for accurate statistics
        $totalJobsCount = (clone $query)->count();

        // Paginate results with lightweight relationships
        $paginated = $query->with([
            'industry:id,created_by,name,slug,logo,website,created_by',
            'state:id,name,code,slug',
            'city:id,name,state_id',
        ])
            ->withCount('applications')
            ->latest('id')
            ->cursorPaginate($limit);

        $formattedData = $this->formatJobCollection($paginated->getCollection(), $currentUser);

        // Resolve searched state information for the response
        $stateData = null;
        if (! empty($stateIds)) {
            $statesQuery = State::query()->select(['id', 'name', 'code', 'slug'])->whereIn('id', $stateIds)->get();
            if (count($stateIds) === 1) {
                $first = $statesQuery->first();
                $stateData = $first ? [
                    'id' => (int) $first->id,
                    'name' => $first->name,
                    'code' => $first->code,
                    'slug' => $first->slug,
                ] : null;
            } else {
                $stateData = $statesQuery->map(fn ($s): array => [
                    'id' => (int) $s->id,
                    'name' => $s->name,
                    'code' => $s->code,
                    'slug' => $s->slug,
                ])->values()->all();
            }
        }

        // Resolve searched cities information for the response
        $citiesData = [];
        $searchedCities = collect();
        if ($cityIds !== [] || $cityNames !== []) {
            $citiesQuery = City::query()->select(['id', 'state_id', 'name']);
            if ($cityIds !== [] && $cityNames !== []) {
                $citiesQuery->where(function ($q) use ($cityIds, $cityNames): void {
                    $q->whereIn('id', $cityIds)
                        ->orWhereIn('name', $cityNames);
                });
            } elseif ($cityIds !== []) {
                $citiesQuery->whereIn('id', $cityIds);
            } else {
                $citiesQuery->whereIn('name', $cityNames);
            }
            $searchedCities = $citiesQuery->get();

            $citiesData = $searchedCities->map(fn ($c): array => [
                'id' => (int) $c->id,
                'name' => $c->name,
            ])->values()->all();
        }

        // Auto-resolve state if state was not explicitly specified but all searched cities belong to a single state
        if ($stateData === null && $searchedCities->isNotEmpty()) {
            $uniqueStateIds = $searchedCities->pluck('state_id')->filter()->unique()->values()->all();
            if (count($uniqueStateIds) === 1) {
                $autoState = State::query()->select(['id', 'name', 'code', 'slug'])->find($uniqueStateIds[0]);
                if ($autoState) {
                    $stateData = [
                        'id' => (int) $autoState->id,
                        'name' => $autoState->name,
                        'code' => $autoState->code,
                        'slug' => $autoState->slug,
                    ];
                }
            }
        }

        $responsePayload = [
            'success' => true,
            'status' => 'success',
            'state' => $stateData,
            'cities' => $citiesData,
            'data' => $formattedData,
            'total_jobs' => $totalJobsCount,
            'stats' => [
                'total_jobs' => $totalJobsCount,
            ],
            'pagination' => [
                'limit' => $paginated->perPage(),
                'per_page' => $paginated->perPage(),
                'next_cursor' => $paginated->nextCursor()?->encode(),
                'prev_cursor' => $paginated->previousCursor()?->encode(),
                'has_more_pages' => $paginated->hasMorePages(),
            ],
        ];

        // Optional city grouping if requested by client (e.g., ?group_by=city)
        if ($request->query('group_by') === 'city' || $request->boolean('grouped')) {
            $responsePayload['grouped_by_city'] = $this->groupJobsByCity(
                $paginated->getCollection(),
                $formattedData,
                $cityIds,
                $cityNames,
                $stateIds,
                (clone $query),
                $request->integer('per_city_limit', 0)
            );
        }

        return response()->json($responsePayload, 200);
    }

    /**
     * Recommended jobs based on authenticated user's job preferences.
     * Partial matching:
     * - Any keyword in preferred title matching job_title or position
     * - Any keyword in preferred position matching position or job_title
     * - Category, network_type, work_mode, employment_type, level, location, salary matching
     * - Highest matching scores ranked first
     * - If no preference is set, falls back to latest active jobs with recommendation guidance
     */
    public function recommendedJobs(Request $request): JsonResponse
    {
        $currentUser = auth('api')->user();

        $limit = min($request->integer('limit', 10), 100);
        $offset = 0;
        if ($request->filled('cursor')) {
            $decoded = base64_decode((string) $request->query('cursor'), true);
            if ($decoded !== false && is_numeric($decoded)) {
                $offset = max(0, (int) $decoded);
            }
        }

        $today = Carbon::today()->toDateString();

        // JIT auto-sync expired jobs
        Cache::remember('industry_jobs_expired_sync_'.$today, 3600, function () use ($today): true {
            IndustryJobPost::where('status', IndustryJobPostStatus::PUBLISHED)
                ->whereNotNull('announcement_end_date')
                ->where('announcement_end_date', '<', $today)
                ->update(['status' => IndustryJobPostStatus::EXPIRED]);

            return true;
        });

        // Retrieve user's job preference
        $preference = $currentUser
            ? UserJobPreference::with(['state:id,name,code,slug', 'city:id,name,state_id'])
                ->where('user_id', $currentUser->id)
                ->first()
            : null;

        $hasPreference = $preference && $preference->hasAnyPreference();

        // Base query: published and active jobs
        $query = IndustryJobPost::query()
            ->visibleToMembers()
            ->select([
                'industry_job_posts.id',
                'industry_job_posts.job_id',
                'industry_job_posts.industry_id',
                'industry_job_posts.created_by',
                'industry_job_posts.job_title',
                'industry_job_posts.slug',
                'industry_job_posts.position',
                'industry_job_posts.work_mode',
                'industry_job_posts.employment_type',
                'industry_job_posts.level',
                'industry_job_posts.experience',
                'industry_job_posts.state_id',
                'industry_job_posts.city_id',
                'industry_job_posts.salary_min',
                'industry_job_posts.salary_max',
                'industry_job_posts.salary_type',
                'industry_job_posts.employment_offering',
                'industry_job_posts.network_type',
                'industry_job_posts.category',
                'industry_job_posts.sub_category',
                'industry_job_posts.status',
                'industry_job_posts.announcement_start_date',
                'industry_job_posts.announcement_end_date',
                'industry_job_posts.created_at',
            ])
            ->where('industry_job_posts.status', IndustryJobPostStatus::PUBLISHED)
            ->where(function ($q) use ($today): void {
                $q->whereNull('industry_job_posts.announcement_start_date')
                    ->orWhere('industry_job_posts.announcement_start_date', '<=', $today);
            })
            ->where(function ($q) use ($today): void {
                $q->whereNull('industry_job_posts.announcement_end_date')
                    ->orWhere('industry_job_posts.announcement_end_date', '>=', $today);
            });

        // Apply all feed filters consistently across both All Jobs and Recommended Jobs
        $this->applyFeedFilters($query, $request, 'industry_job_posts');

        $matchedPreference = false;

        if ($hasPreference) {
            $scoreExpressions = [];
            $bindings = [];

            // 1. Preferred Job Title keywords (words >= 3 letters)
            if (! empty($preference->job_title)) {
                $titleKeywords = $this->extractKeywords($preference->job_title);
                foreach ($titleKeywords as $word) {
                    $scoreExpressions[] = "(CASE WHEN LOWER(industry_job_posts.job_title) LIKE ? OR LOWER(COALESCE(industry_job_posts.position, '')) LIKE ? THEN 3 ELSE 0 END)";
                    $bindings[] = '%'.strtolower($word).'%';
                    $bindings[] = '%'.strtolower($word).'%';
                }
                // Exact title bonus
                $scoreExpressions[] = '(CASE WHEN LOWER(industry_job_posts.job_title) = ? THEN 3 ELSE 0 END)';
                $bindings[] = strtolower(trim($preference->job_title));
            }

            // 2. Preferred Position keywords
            if (! empty($preference->position)) {
                $positionKeywords = $this->extractKeywords($preference->position);
                foreach ($positionKeywords as $word) {
                    $scoreExpressions[] = "(CASE WHEN LOWER(COALESCE(industry_job_posts.position, '')) LIKE ? OR LOWER(industry_job_posts.job_title) LIKE ? THEN 3 ELSE 0 END)";
                    $bindings[] = '%'.strtolower($word).'%';
                    $bindings[] = '%'.strtolower($word).'%';
                }
                // Exact position bonus
                $scoreExpressions[] = "(CASE WHEN LOWER(COALESCE(industry_job_posts.position, '')) = ? THEN 3 ELSE 0 END)";
                $bindings[] = strtolower(trim($preference->position));
            }

            // 3. Network type
            if (! empty($preference->network_type)) {
                $scoreExpressions[] = "(CASE WHEN LOWER(COALESCE(industry_job_posts.network_type, '')) = ? THEN 2 ELSE 0 END)";
                $bindings[] = strtolower(trim($preference->network_type));
            }

            // 4. Category
            if (! empty($preference->category)) {
                $scoreExpressions[] = "(CASE WHEN LOWER(COALESCE(industry_job_posts.category, '')) LIKE ? THEN 2 ELSE 0 END)";
                $bindings[] = '%'.strtolower(trim($preference->category)).'%';
            }

            // 5. Employment offering
            if (! empty($preference->employment_offering)) {
                $scoreExpressions[] = "(CASE WHEN LOWER(COALESCE(industry_job_posts.employment_offering, '')) = ? THEN 2 ELSE 0 END)";
                $bindings[] = strtolower(trim($preference->employment_offering));
            }

            // 6. Work mode
            if (! empty($preference->work_mode)) {
                $scoreExpressions[] = "(CASE WHEN LOWER(COALESCE(industry_job_posts.work_mode, '')) = ? THEN 2 ELSE 0 END)";
                $bindings[] = strtolower(trim($preference->work_mode));
            }

            // 7. Employment type
            if (! empty($preference->employment_type)) {
                $scoreExpressions[] = "(CASE WHEN LOWER(COALESCE(industry_job_posts.employment_type, '')) = ? THEN 2 ELSE 0 END)";
                $bindings[] = strtolower(trim($preference->employment_type));
            }

            // 8. Level
            if (! empty($preference->level)) {
                $scoreExpressions[] = "(CASE WHEN LOWER(COALESCE(industry_job_posts.level, '')) LIKE ? THEN 1 ELSE 0 END)";
                $bindings[] = '%'.strtolower(trim($preference->level)).'%';
            }

            // 9. Experience
            if (! empty($preference->experience)) {
                $scoreExpressions[] = "(CASE WHEN LOWER(COALESCE(industry_job_posts.experience, '')) LIKE ? THEN 1 ELSE 0 END)";
                $bindings[] = '%'.strtolower(trim($preference->experience)).'%';
            }

            // 10. State & City
            if (! empty($preference->state_id)) {
                $scoreExpressions[] = '(CASE WHEN industry_job_posts.state_id = ? THEN 2 ELSE 0 END)';
                $bindings[] = (int) $preference->state_id;
            }
            if (! empty($preference->city_id)) {
                $scoreExpressions[] = '(CASE WHEN industry_job_posts.city_id = ? THEN 2 ELSE 0 END)';
                $bindings[] = (int) $preference->city_id;
            }

            // 11. Salary overlap
            if ($preference->salary_min !== null && $preference->salary_max !== null) {
                $scoreExpressions[] = '(CASE WHEN (industry_job_posts.salary_max IS NULL OR industry_job_posts.salary_max >= ?) AND (industry_job_posts.salary_min IS NULL OR industry_job_posts.salary_min <= ?) THEN 2 ELSE 0 END)';
                $bindings[] = $preference->salary_min;
                $bindings[] = $preference->salary_max;
            } elseif ($preference->salary_min !== null) {
                $scoreExpressions[] = '(CASE WHEN industry_job_posts.salary_max >= ? OR (industry_job_posts.salary_max IS NULL AND industry_job_posts.salary_min >= ?) THEN 2 ELSE 0 END)';
                $bindings[] = $preference->salary_min;
                $bindings[] = $preference->salary_min;
            } elseif ($preference->salary_max !== null) {
                $scoreExpressions[] = '(CASE WHEN industry_job_posts.salary_min <= ? OR (industry_job_posts.salary_min IS NULL AND industry_job_posts.salary_max <= ?) THEN 2 ELSE 0 END)';
                $bindings[] = $preference->salary_max;
                $bindings[] = $preference->salary_max;
            }

            if ($scoreExpressions !== []) {
                $scoreSql = implode(' + ', $scoreExpressions);
                $query->selectRaw("({$scoreSql}) as match_score", $bindings);

                // Clone query to check if any scored jobs exist
                $testQuery = (clone $query)->having('match_score', '>', 0);
                $matchedCount = $testQuery->count();

                if ($matchedCount > 0) {
                    $matchedPreference = true;
                    $query->having('match_score', '>', 0);
                    $query->orderByDesc('match_score')->orderByDesc('industry_job_posts.id');
                } else {
                    $query->orderByDesc('industry_job_posts.id');
                }
            } else {
                $query->selectRaw('0 as match_score');
                $query->orderByDesc('industry_job_posts.id');
            }
        } else {
            $query->selectRaw('0 as match_score');
            $query->orderByDesc('industry_job_posts.id');
        }

        $totalJobsCount = (clone $query)->count();

        $jobs = $query->with([
            'industry:id,created_by,name,slug,logo,website,created_by',
            'state:id,name,code,slug',
            'city:id,name,state_id',
        ])
            ->withCount('applications')
            ->skip($offset)
            ->take($limit + 1)
            ->get();

        $hasMorePages = $jobs->count() > $limit;
        $paginatedItems = $jobs->take($limit);

        $formattedData = $this->formatJobCollection($paginatedItems, $currentUser, $preference);

        $nextCursor = $hasMorePages ? base64_encode((string) ($offset + $limit)) : null;
        $prevCursor = $offset > 0 ? base64_encode((string) max(0, $offset - $limit)) : null;

        return response()->json([
            'success' => true,
            'status' => 'success',
            'has_preference' => $hasPreference,
            'matched_preference' => $matchedPreference,
            'preference' => $preference ? [
                'id' => $preference->id,
                'job_title' => $preference->job_title,
                'position' => $preference->position,
                'network_type' => $preference->network_type,
                'category' => $preference->category,
                'sub_category' => $preference->sub_category,
                'employment_offering' => $preference->employment_offering,
                'work_mode' => $preference->work_mode,
                'employment_type' => $preference->employment_type,
                'level' => $preference->level,
                'experience' => $preference->experience,
                'salary_type' => $preference->salary_type,
                'salary_min' => $preference->salary_min,
                'salary_max' => $preference->salary_max,
                'state_id' => $preference->state_id,
                'state' => $preference->state ? [
                    'id' => $preference->state->id,
                    'name' => $preference->state->name,
                    'code' => $preference->state->code,
                ] : null,
                'city_id' => $preference->city_id,
                'city' => $preference->city ? [
                    'id' => $preference->city->id,
                    'name' => $preference->city->name,
                ] : null,
            ] : null,
            'data' => $formattedData,
            'total_jobs' => $totalJobsCount,
            'stats' => [
                'total_jobs' => $totalJobsCount,
            ],
            'pagination' => [
                'limit' => $limit,
                'per_page' => $limit,
                'next_cursor' => $nextCursor,
                'prev_cursor' => $prevCursor,
                'has_more_pages' => $hasMorePages,
            ],
        ], 200);
    }

    /**
     * Top job picks for the current user based on preferences, engagement, and activity.
     */
    public function topJobPicks(Request $request): JsonResponse
    {
        $currentUser = auth('api')->user();
        $limit = min($request->integer('limit', 4), 20);
        $today = Carbon::today()->toDateString();

        // JIT auto-sync expired jobs
        Cache::remember('industry_jobs_expired_sync_'.$today, 3600, function () use ($today): true {
            IndustryJobPost::where('status', IndustryJobPostStatus::PUBLISHED)
                ->whereNotNull('announcement_end_date')
                ->where('announcement_end_date', '<', $today)
                ->update(['status' => IndustryJobPostStatus::EXPIRED]);

            return true;
        });

        // Retrieve user's job preference
        $preference = $currentUser
            ? UserJobPreference::with(['state:id,name,code,slug', 'city:id,name,state_id'])
                ->where('user_id', $currentUser->id)
                ->first()
            : null;

        $hasPreference = $preference && $preference->hasAnyPreference();

        // Base query: published and active jobs
        $query = IndustryJobPost::query()
            ->visibleToMembers()
            ->select([
                'industry_job_posts.id',
                'industry_job_posts.job_id',
                'industry_job_posts.industry_id',
                'industry_job_posts.created_by',
                'industry_job_posts.job_title',
                'industry_job_posts.slug',
                'industry_job_posts.position',
                'industry_job_posts.work_mode',
                'industry_job_posts.employment_type',
                'industry_job_posts.level',
                'industry_job_posts.experience',
                'industry_job_posts.state_id',
                'industry_job_posts.city_id',
                'industry_job_posts.salary_min',
                'industry_job_posts.salary_max',
                'industry_job_posts.salary_type',
                'industry_job_posts.employment_offering',
                'industry_job_posts.network_type',
                'industry_job_posts.category',
                'industry_job_posts.sub_category',
                'industry_job_posts.status',
                'industry_job_posts.job_description',
                'industry_job_posts.announcement_start_date',
                'industry_job_posts.announcement_end_date',
                'industry_job_posts.created_at',
            ])
            ->where('industry_job_posts.status', IndustryJobPostStatus::PUBLISHED)
            ->where(function ($q) use ($today): void {
                $q->whereNull('industry_job_posts.announcement_start_date')
                    ->orWhere('industry_job_posts.announcement_start_date', '<=', $today);
            })
            ->where(function ($q) use ($today): void {
                $q->whereNull('industry_job_posts.announcement_end_date')
                    ->orWhere('industry_job_posts.announcement_end_date', '>=', $today);
            });

        // Exclude specific job ID (e.g. current job being viewed)
        if ($request->filled('exclude_id')) {
            $query->where('industry_job_posts.id', '!=', (int) $request->query('exclude_id'));
        }

        // Exclude jobs already applied by the current user
        if ($currentUser) {
            $query->whereDoesntHave('applications', function ($q) use ($currentUser): void {
                $q->where('applicant_id', $currentUser->id);
            });
        }

        // Scoring based on user preferences
        if ($hasPreference) {
            $scoreExpressions = [];
            $bindings = [];

            if (! empty($preference->job_title)) {
                $titleKeywords = $this->extractKeywords($preference->job_title);
                foreach ($titleKeywords as $word) {
                    $scoreExpressions[] = "(CASE WHEN LOWER(industry_job_posts.job_title) LIKE ? OR LOWER(COALESCE(industry_job_posts.position, '')) LIKE ? THEN 3 ELSE 0 END)";
                    $bindings[] = '%'.strtolower($word).'%';
                    $bindings[] = '%'.strtolower($word).'%';
                }
                $scoreExpressions[] = '(CASE WHEN LOWER(industry_job_posts.job_title) = ? THEN 3 ELSE 0 END)';
                $bindings[] = strtolower(trim($preference->job_title));
            }

            if (! empty($preference->position)) {
                $posKeywords = $this->extractKeywords($preference->position);
                foreach ($posKeywords as $word) {
                    $scoreExpressions[] = "(CASE WHEN LOWER(COALESCE(industry_job_posts.position, '')) LIKE ? OR LOWER(industry_job_posts.job_title) LIKE ? THEN 3 ELSE 0 END)";
                    $bindings[] = '%'.strtolower($word).'%';
                    $bindings[] = '%'.strtolower($word).'%';
                }
                $scoreExpressions[] = "(CASE WHEN LOWER(COALESCE(industry_job_posts.position, '')) = ? THEN 3 ELSE 0 END)";
                $bindings[] = strtolower(trim($preference->position));
            }

            if (! empty($preference->network_type)) {
                $scoreExpressions[] = "(CASE WHEN LOWER(COALESCE(industry_job_posts.network_type, '')) = ? THEN 2 ELSE 0 END)";
                $bindings[] = strtolower(trim($preference->network_type));
            }

            if (! empty($preference->work_mode)) {
                $scoreExpressions[] = "(CASE WHEN LOWER(COALESCE(industry_job_posts.work_mode, '')) = ? THEN 2 ELSE 0 END)";
                $bindings[] = strtolower(trim($preference->work_mode));
            }

            if (! empty($preference->employment_type)) {
                $scoreExpressions[] = "(CASE WHEN LOWER(COALESCE(industry_job_posts.employment_type, '')) = ? THEN 2 ELSE 0 END)";
                $bindings[] = strtolower(trim($preference->employment_type));
            }

            if ($scoreExpressions !== []) {
                $scoreSql = implode(' + ', $scoreExpressions);
                $query->selectRaw("({$scoreSql}) as match_score", $bindings);
                $query->orderByDesc('match_score');
            } else {
                $query->selectRaw('0 as match_score');
            }
        } else {
            $query->selectRaw('0 as match_score');
        }

        // Secondary order: applications count (popularity) and newest
        $jobs = $query->with([
            'industry:id,created_by,name,slug,logo,website,created_by',
            'state:id,name,code,slug',
            'city:id,name,state_id',
        ])
            ->withCount('applications')
            ->orderByDesc('applications_count')
            ->orderByDesc('industry_job_posts.id')
            ->take($limit)
            ->get();

        $formattedData = $this->formatJobCollection($jobs, $currentUser, $preference);

        return response()->json([
            'status' => 'success',
            'data' => $formattedData,
        ], 200);
    }

    /**
     * Get active jobs filtered by state_id and employment_offering
     */
    public function jobsByStateAndOffering(Request $request): JsonResponse
    {
        $currentUser = auth('api')->user();
        $today = Carbon::today()->toDateString();

        $query = IndustryJobPost::query()
            ->visibleToMembers()
            ->select([
                'id',
                'job_id',
                'industry_id',
                'created_by',
                'job_title',
                'slug',
                'position',
                'work_mode',
                'employment_type',
                'level',
                'experience',
                'state_id',
                'city_id',
                'salary_min',
                'salary_max',
                'salary_type',
                'employment_offering',
                'network_type',
                'category',
                'sub_category',
                'status',
                'announcement_start_date',
                'announcement_end_date',
                'created_at',
            ])
            ->where('status', IndustryJobPostStatus::PUBLISHED)
            ->where(function ($q) use ($today): void {
                $q->whereNull('announcement_start_date')
                    ->orWhere('announcement_start_date', '<=', $today);
            })
            ->where(function ($q) use ($today): void {
                $q->whereNull('announcement_end_date')
                    ->orWhere('announcement_end_date', '>=', $today);
            });

        // Filter by state_id or code (supports single ID/code, array, or comma-separated)
        $stateFilter = $this->resolveStateFilter($request);
        $stateIds = $stateFilter['state_ids'];
        $requestedCodes = $stateFilter['requested_codes'];

        if ($stateFilter['has_filter']) {
            if (! empty($stateIds)) {
                $query->whereIn('state_id', $stateIds);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        // Optional network_type filter
        if ($request->filled('network_type')) {
            $networkTypes = $this->normalizeArrayInput($request->input('network_type'));
            if ($networkTypes !== []) {
                $query->whereIn('network_type', $networkTypes);
            }
        }

        // Search filter by job_title, job_id, position, or numeric id
        $search = trim((string) $request->input('search', $request->input('query', $request->input('q', ''))));
        if ($search !== '') {
            $query->where(function ($q) use ($search): void {
                $q->where('job_title', 'LIKE', "%{$search}%")
                    ->orWhere('job_id', 'LIKE', "%{$search}%")
                    ->orWhere('position', 'LIKE', "%{$search}%");

                if (is_numeric($search)) {
                    $q->orWhere('id', (int) $search);
                }
            });
        }

        // Aggregate counts by employment offering before applying employment_offering filter
        $statsQuery = clone $query;
        $statsQuery->getQuery()->columns = null;
        $offeringStats = $statsQuery
            ->selectRaw("
                COUNT(CASE WHEN LOWER(employment_offering) = 'private' THEN 1 END) as private_jobs_count,
                COUNT(CASE WHEN LOWER(employment_offering) IN ('state', 'public') THEN 1 END) as state_jobs_count
            ")
            ->first();

        $privateJobsCount = (int) ($offeringStats->private_jobs_count ?? 0);
        $stateJobsCount = (int) ($offeringStats->state_jobs_count ?? 0);

        // Filter by employment_offering (supports single, array, or comma-separated)
        $rawOfferings = $request->input('employment_offering', $request->input('employment_offerings'));
        $offerings = $this->normalizeArrayInput($rawOfferings);
        if ($offerings !== []) {
            $effectiveOfferings = $offerings;
            if (in_array('state', $offerings, true) && ! in_array('public', $offerings, true)) {
                $effectiveOfferings[] = 'public';
            }
            $query->whereIn('employment_offering', $effectiveOfferings);
        }

        $limit = min($request->integer('limit', $request->integer('per_page', 10)), 100);

        // Filtered total count for accurate statistics
        $totalJobsCount = (clone $query)->count();

        $paginated = $query->with([
            'industry:id,created_by,name,slug,logo,website,created_by',
            'state:id,name,code,slug',
            'city:id,name,state_id',
        ])
            ->withCount('applications')
            ->latest('id')
            ->cursorPaginate($limit);

        $formattedData = $this->formatJobCollection($paginated->getCollection(), $currentUser);

        $stateData = null;
        if (! empty($stateIds)) {
            $statesQuery = State::query()->select(['id', 'name', 'code', 'slug'])->whereIn('id', $stateIds)->get();
            if (count($stateIds) === 1) {
                $first = $statesQuery->first();
                $stateData = $first ? [
                    'id' => $first->id,
                    'name' => $first->name,
                    'code' => $first->code,
                    'slug' => $first->slug,
                ] : null;
            } else {
                $stateData = $statesQuery->map(fn ($s): array => [
                    'id' => $s->id,
                    'name' => $s->name,
                    'code' => $s->code,
                    'slug' => $s->slug,
                ])->values()->all();
            }
        }

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Jobs filtered by state and employment offering retrieved successfully.',
            'state' => $stateData,
            'data' => $formattedData,
            'total_jobs' => $totalJobsCount,
            'private_jobs_count' => $privateJobsCount,
            'state_jobs_count' => $stateJobsCount,
            'pagination' => [
                'limit' => $paginated->perPage(),
                'per_page' => $paginated->perPage(),
                'next_cursor' => $paginated->nextCursor()?->encode(),
                'prev_cursor' => $paginated->previousCursor()?->encode(),
                'has_more_pages' => $paginated->hasMorePages(),
            ],
            'filters' => [
                'search' => $search !== '' ? $search : null,
                'state_id' => ! empty($stateIds) ? (count($stateIds) === 1 ? reset($stateIds) : array_values($stateIds)) : null,
                'code' => ! empty($requestedCodes)
                    ? (count($requestedCodes) === 1 ? reset($requestedCodes) : array_values($requestedCodes))
                    : (is_array($stateData) && isset($stateData['code']) ? $stateData['code'] : null),
                'employment_offering' => $offerings !== [] ? (count($offerings) === 1 ? reset($offerings) : array_values($offerings)) : null,
            ],
        ], 200);
    }

    /**
     * Get active jobs count grouped by state with optional network_type and related filters.
     */
    public function jobsCountByState(Request $request): JsonResponse
    {
        $today = Carbon::today()->toDateString();

        // JIT auto-sync: Automatically update past-deadline published jobs to expired
        Cache::remember('industry_jobs_expired_sync_'.$today, 3600, function () use ($today): true {
            IndustryJobPost::where('status', IndustryJobPostStatus::PUBLISHED)
                ->whereNotNull('announcement_end_date')
                ->where('announcement_end_date', '<', $today)
                ->update(['status' => IndustryJobPostStatus::EXPIRED]);

            return true;
        });

        // Base query: Published active jobs with assigned state
        $query = IndustryJobPost::query()
            ->visibleToMembers()
            ->where('status', IndustryJobPostStatus::PUBLISHED)
            ->where(function ($q) use ($today): void {
                $q->whereNull('announcement_start_date')
                    ->orWhere('announcement_start_date', '<=', $today);
            })
            ->where(function ($q) use ($today): void {
                $q->whereNull('announcement_end_date')
                    ->orWhere('announcement_end_date', '>=', $today);
            })
            ->whereNotNull('state_id');

        // Filter by network_type (supports single string, comma-separated, or array)
        $rawNetworkType = $request->input('network_type');
        $networkTypes = $this->normalizeArrayInput($rawNetworkType);
        if ($networkTypes !== []) {
            $query->whereIn('network_type', $networkTypes);
        }

        // Optional filter by employment_offering
        $rawOfferings = $request->input('employment_offering', $request->input('employment_offerings'));
        $offerings = $this->normalizeArrayInput($rawOfferings);
        if ($offerings !== []) {
            $query->whereIn('employment_offering', $offerings);
        }

        // Optional filter by work_mode
        $rawWorkModes = $request->input('work_mode');
        $workModes = $this->normalizeArrayInput($rawWorkModes);
        if ($workModes !== []) {
            $query->whereIn('work_mode', $workModes);
        }

        // Optional filter by category (also matches sub_category when sub_category isn't explicitly passed)
        $rawCategories = $request->input('category');
        $categories = $this->normalizeArrayInput($rawCategories);
        if ($categories !== []) {
            $query->where(function ($q) use ($categories): void {
                $q->whereIn('category', $categories)
                    ->orWhereIn('sub_category', $categories);
            });
        }

        // Optional filter by state_id / state_ids or code / codes
        $stateFilter = $this->resolveStateFilter($request);
        $stateIds = $stateFilter['state_ids'] ?? [];
        if ($stateFilter['has_filter']) {
            if (! empty($stateFilter['state_ids'])) {
                $query->whereIn('state_id', $stateFilter['state_ids']);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        // Aggregate counts grouped by state_id and network_type
        $aggregatedRows = (clone $query)
            ->selectRaw('state_id, network_type, COUNT(*) as count')
            ->groupBy('state_id', 'network_type')
            ->get();

        $stateActiveCounts = [];
        $stateBreakdowns = [];
        $networkTypeTotals = [];
        $totalJobs = 0;

        foreach ($aggregatedRows as $row) {
            $sId = (int) $row->state_id;
            $nType = (string) ($row->network_type ?? 'unspecified');
            $c = (int) $row->count;

            $stateActiveCounts[$sId] = ($stateActiveCounts[$sId] ?? 0) + $c;
            $stateBreakdowns[$sId][$nType] = ($stateBreakdowns[$sId][$nType] ?? 0) + $c;
            $networkTypeTotals[$nType] = ($networkTypeTotals[$nType] ?? 0) + $c;
            $totalJobs += $c;
        }

        // Fetch states (all states by default, or filtered if specific state_ids provided)
        $statesQuery = State::query()->select(['id', 'name', 'code', 'slug']);
        if (! empty($stateIds)) {
            $statesQuery->whereIn('id', $stateIds);
        }
        $states = $statesQuery->orderBy('name')->get();

        $onlyWithJobs = $request->boolean('only_with_jobs') || $request->boolean('only_active');
        $result = [];

        foreach ($states as $state) {
            $count = $stateActiveCounts[$state->id] ?? 0;

            if (! $onlyWithJobs || $count > 0) {
                $result[] = [
                    'state_id' => $state->id,
                    'state_name' => $state->name,
                    'state_code' => $state->code,
                    'state_slug' => $state->slug,
                    'active_jobs_count' => $count,
                    'network_types_breakdown' => $stateBreakdowns[$state->id] ?? [],
                ];
            }
        }

        // Optional sorting: if sort=count or order_by=count, sort by active_jobs_count descending
        $sortBy = strtolower((string) $request->input('sort', $request->input('order_by', 'name')));
        if (in_array($sortBy, ['count', 'jobs_count', 'active_jobs_count'], true)) {
            usort($result, fn (array $a, array $b): int => $b['active_jobs_count'] <=> $a['active_jobs_count']);
        }

        return response()->json([
            'success' => true,
            'status' => 'success',
            'message' => 'Active jobs count by state retrieved successfully.',
            'total_active_jobs' => $totalJobs,
            'total_states' => count($result),
            'summary' => [
                'total_active_jobs' => $totalJobs,
                'total_states_with_jobs' => count($stateActiveCounts),
                'total_states_count' => $states->count(),
                'network_types' => $networkTypeTotals,
            ],
            'filters' => [
                'network_type' => $networkTypes !== [] ? (count($networkTypes) === 1 ? reset($networkTypes) : array_values($networkTypes)) : null,
                'employment_offering' => $offerings !== [] ? (count($offerings) === 1 ? reset($offerings) : array_values($offerings)) : null,
                'work_mode' => $workModes !== [] ? (count($workModes) === 1 ? reset($workModes) : array_values($workModes)) : null,
                'category' => $categories !== [] ? (count($categories) === 1 ? reset($categories) : array_values($categories)) : null,
                'state_id' => ! empty($stateIds) ? (count($stateIds) === 1 ? reset($stateIds) : array_values($stateIds)) : null,
                'only_with_jobs' => $onlyWithJobs,
            ],
            'data' => $result,
        ], 200);
    }

    /**
     * Job list formatter
     */
    private function formatJobCollection($jobs, $currentUser, ?UserJobPreference $preference = null): array
    {
        if ($jobs->isEmpty()) {
            return [];
        }

        $jobIds = $jobs->pluck('id')->all();

        $userIndustryIds = ($currentUser)
            ? Industry::where('created_by', $currentUser->id)->pluck('id')->flip()->all()
            : [];

        $likedJobIds = ($currentUser && ! empty($jobIds))
            ? IndustryJobPostLike::where('user_id', $currentUser->id)
                ->whereIn('industry_job_post_id', $jobIds)
                ->pluck('industry_job_post_id')
                ->flip()
                ->all()
            : [];

        $savedJobIds = ($currentUser && ! empty($jobIds))
            ? IndustryJobPostSave::where('user_id', $currentUser->id)
                ->whereIn('industry_job_post_id', $jobIds)
                ->pluck('industry_job_post_id')
                ->flip()
                ->all()
            : [];

        $appliedJobs = ($currentUser && ! empty($jobIds))
            ? IndustryJobApplication::where('applicant_id', $currentUser->id)
                ->whereIn('job_id', $jobIds)
                ->pluck('status', 'job_id')
                ->all()
            : [];

        return $jobs->map(fn (IndustryJobPost $job): array => $this->formatJobPost($job, $likedJobIds, $savedJobIds, $appliedJobs, $userIndustryIds, $currentUser, $preference))->values()->all();
    }

    /**
     * Lightweight job post data format
     */
    private function formatJobPost(
        IndustryJobPost $job,
        array $likedJobIds = [],
        array $savedJobIds = [],
        array $appliedJobs = [],
        array $userIndustryIds = [],
        $currentUser = null,
        ?UserJobPreference $preference = null
    ): array {
        $locationParts = array_filter([
            $job->city?->name,
            $job->state?->name,
        ]);
        $locationText = $locationParts !== [] ? implode(', ', $locationParts) : null;

        $status = $job->status instanceof \BackedEnum
            ? $job->status->value
            : ($job->status !== null ? (string) $job->status : null);

        if ($status === IndustryJobPostStatus::PUBLISHED->value && $job->isExpired()) {
            $status = IndustryJobPostStatus::EXPIRED->value;
        }

        $isOwnIndustry = $currentUser && (
            ((int) $job->created_by === (int) $currentUser->id) ||
            ($job->industry_id && isset($userIndustryIds[$job->industry_id])) ||
            ($job->industry && (int) $job->industry->created_by === (int) $currentUser->id)
        );

        return [
            'id' => $job->id,
            'job_id' => $job->job_id,
            'job_title' => $job->job_title,
            'slug' => $job->slug,
            'position' => $job->position,
            'status' => $status,

            'work_mode' => $job->work_mode,
            'employment_type' => $job->employment_type,
            'location' => $locationText,
            'applications_count' => $job->applications_count ?? 0,
            'created_at_human' => $job->created_at?->diffForHumans(),
            'job_description' => $job->job_description ? Str::limit(strip_tags($job->job_description), 140) : null,

            'is_saved' => isset($savedJobIds[$job->id]),
            'is_liked' => isset($likedJobIds[$job->id]),
            'is_applied' => isset($appliedJobs[$job->id]),
            'application_status' => $appliedJobs[$job->id] ?? null,

            'network_type' => $job->network_type,
            'employment_offering' => $job->employment_offering,
            'category' => $job->category,
            'sub_category' => $job->sub_category,
            'level' => $job->level,
            'experience' => $job->experience,
            'salary_type' => $job->salary_type,
            'salary_min' => $job->salary_min,
            'salary_max' => $job->salary_max,
            'state_id' => $job->state_id,
            'state_name' => $job->state?->name,
            'city_id' => $job->city_id,
            'city_name' => $job->city?->name,
            'match_score' => (int) ($job->match_score ?? 0),
            'matched_criteria' => $this->determineMatchedCriteria($job, $preference),

            'industry' => [
                'id' => $job->industry?->id,
                'name' => $job->industry?->name,
                'slug' => $job->industry?->slug,
                'logo' => $job->industry?->logo,
                'has_verified_badge' => (bool) $job->industry?->has_verified_badge,
                'website' => $job->industry?->website ?? $job->website,
                'is_own_industry' => $isOwnIndustry,
            ],
        ];
    }

    /**
     * Extract meaningful keywords from a title or phrase (ignoring short words and common stopwords).
     *
     * @return string[]
     */
    private function extractKeywords(?string $text): array
    {
        if (empty($text)) {
            return [];
        }

        $stopwords = [
            'and', 'the', 'of', 'for', 'with', 'in', 'at', 'by', 'from', 'to',
            'a', 'an', 'is', 'are', 'or', 'on', 'as', 'into', 'like', 'than',
        ];

        $clean = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $text);
        $words = preg_split('/\s+/', strtolower($clean), -1, PREG_SPLIT_NO_EMPTY);

        $meaningful = array_filter($words, fn ($w): bool => mb_strlen($w) >= 3 && ! in_array($w, $stopwords, true));

        return array_values(array_unique($meaningful));
    }

    /**
     * Determine which preference criteria matched a specific job.
     */
    private function determineMatchedCriteria(IndustryJobPost $job, ?UserJobPreference $preference): array
    {
        if (! $preference instanceof UserJobPreference || ! $preference->hasAnyPreference()) {
            return [];
        }

        $matches = [];

        // Title match
        if (! empty($preference->job_title)) {
            $keywords = $this->extractKeywords($preference->job_title);
            foreach ($keywords as $kw) {
                if (
                    stripos($job->job_title ?? '', $kw) !== false ||
                    stripos($job->position ?? '', $kw) !== false
                ) {
                    $matches[] = 'Title: '.$job->job_title;
                    break;
                }
            }
        }

        // Position match
        if (! empty($preference->position)) {
            $keywords = $this->extractKeywords($preference->position);
            foreach ($keywords as $kw) {
                if (
                    stripos($job->position ?? '', $kw) !== false ||
                    stripos($job->job_title ?? '', $kw) !== false
                ) {
                    $matches[] = 'Position: '.($job->position ?? $job->job_title);
                    break;
                }
            }
        }

        // Network
        if (! empty($preference->network_type) && strcasecmp($job->network_type ?? '', $preference->network_type) === 0) {
            $matches[] = ucfirst($job->network_type);
        }

        // Work mode
        if (! empty($preference->work_mode) && strcasecmp($job->work_mode ?? '', $preference->work_mode) === 0) {
            $modeLabel = match (strtolower($job->work_mode)) {
                'remote' => 'Remote',
                'hybrid' => 'Hybrid',
                'on_site', 'on-site' => 'On-site',
                default => ucfirst($job->work_mode),
            };
            $matches[] = $modeLabel;
        }

        // Employment type
        if (! empty($preference->employment_type) && strcasecmp($job->employment_type ?? '', $preference->employment_type) === 0) {
            $typeLabel = match (strtolower($job->employment_type)) {
                'full_time', 'full-time' => 'Full-time',
                'part_time', 'part-time' => 'Part-time',
                'short_term', 'short-term' => 'Short-term',
                'contract' => 'Contract',
                'internship' => 'Internship',
                default => ucfirst($job->employment_type),
            };
            $matches[] = $typeLabel;
        }

        // Category
        if (! empty($preference->category) && stripos($job->category ?? '', (string) $preference->category) !== false) {
            $matches[] = $job->category;
        }

        // Level
        if (! empty($preference->level) && stripos($job->level ?? '', (string) $preference->level) !== false) {
            $matches[] = $job->level;
        }

        // Location
        if (! empty($preference->state_id) && (int) $job->state_id === (int) $preference->state_id) {
            $matches[] = $job->state?->name ?? 'State Match';
        }
        if (! empty($preference->city_id) && (int) $job->city_id === (int) $preference->city_id) {
            $matches[] = $job->city?->name ?? 'City Match';
        }

        // Salary
        if ($preference->salary_min !== null || $preference->salary_max !== null) {
            $salaryOverlaps = true;
            if ($preference->salary_min !== null && $job->salary_max !== null && $job->salary_max < $preference->salary_min) {
                $salaryOverlaps = false;
            }
            if ($preference->salary_max !== null && $job->salary_min !== null && $job->salary_min > $preference->salary_max) {
                $salaryOverlaps = false;
            }
            if ($salaryOverlaps && ($job->salary_min !== null || $job->salary_max !== null)) {
                $matches[] = 'Salary Match';
            }
        }

        return array_values(array_unique($matches));
    }

    /**
     * Apply standardized job feed filters across Jobs Feed and Recommended Jobs endpoints.
     *
     * @return array{state_ids: int[], city_ids: int[], city_names: string[]}
     */
    private function applyFeedFilters($query, Request $request, string $tablePrefix = ''): array
    {
        $col = fn (string $column): string => $tablePrefix !== '' ? "{$tablePrefix}.{$column}" : $column;

        $tab = strtolower((string) $request->query('tab', 'all'));
        $search = trim((string) $request->query('search', ''));
        $networkType = $request->query('network_type');
        $employmentOffering = $request->query('employment_offering');
        $workMode = $request->query('work_mode');
        $employmentType = $request->query('employment_type');
        $category = $request->query('category');
        $subCategory = $request->query('sub_category');
        $salaryType = $request->query('salary_type');

        // Tab filter
        if ($tab === 'remote') {
            $query->where($col('work_mode'), 'remote');
        } elseif ($tab === 'hybrid') {
            $query->where($col('work_mode'), 'hybrid');
        } elseif (in_array($tab, ['on_site', 'on-site'], true)) {
            $query->where($col('work_mode'), 'on_site');
        } elseif (in_array($tab, ['full_time', 'full-time'], true)) {
            $query->where($col('employment_type'), 'full_time');
        } elseif (in_array($tab, ['part_time', 'part-time'], true)) {
            $query->where($col('employment_type'), 'part_time');
        } elseif (in_array($tab, ['short_term', 'short-term'], true)) {
            $query->where($col('employment_type'), 'short_term');
        } elseif ($tab === 'contract') {
            $query->where($col('employment_type'), 'contract');
        } elseif ($tab === 'internship') {
            $query->where($col('employment_type'), 'internship');
        }

        // Search filter
        if ($search !== '') {
            $query->where(function ($q) use ($search, $col): void {
                $q->where($col('job_title'), 'LIKE', "%{$search}%")
                    ->orWhere($col('job_id'), 'LIKE', "%{$search}%")
                    ->orWhere($col('position'), 'LIKE', "%{$search}%");
            });
        }

        // Network type (supports single, array, comma-separated)
        $networkTypes = $this->normalizeArrayInput($networkType);
        if ($networkTypes !== []) {
            $query->whereIn($col('network_type'), $networkTypes);
        }

        // Employment offering (supports single, array, comma-separated)
        $offerings = $this->normalizeArrayInput($employmentOffering);
        if ($offerings !== []) {
            $query->whereIn($col('employment_offering'), $offerings);
        }

        // Work mode (supports single, array, comma-separated; handles on-site/onsite aliases)
        $rawWorkModes = $this->normalizeArrayInput($workMode);
        if ($rawWorkModes !== []) {
            $workModes = array_values(array_unique(array_merge(
                $rawWorkModes,
                array_map(function (string $mode): string {
                    $norm = strtolower($mode);
                    if (in_array($norm, ['on-site', 'onsite'], true)) {
                        return 'on_site';
                    }

                    return $norm;
                }, $rawWorkModes)
            )));
            $query->whereIn($col('work_mode'), $workModes);
        }

        // Employment type (excludes generic 'all' token so selecting "All" never returns 0 jobs)
        $rawEmploymentTypes = array_values(array_filter(
            $this->normalizeArrayInput($employmentType),
            fn (string $type): bool => strtolower($type) !== 'all'
        ));
        if ($rawEmploymentTypes !== []) {
            $employmentTypes = array_values(array_unique(array_merge(
                $rawEmploymentTypes,
                array_map(fn (string $t): string => str_replace('-', '_', strtolower($t)), $rawEmploymentTypes)
            )));
            $query->whereIn($col('employment_type'), $employmentTypes);
        }

        // State filter (supports state_id, state_ids[], code, codes, and state name strings)
        $stateFilter = $this->resolveStateFilter($request);
        $stateIds = $stateFilter['state_ids'];
        if ($stateFilter['has_filter']) {
            if (! empty($stateIds)) {
                $query->whereIn($col('state_id'), $stateIds);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        // City filter (supports city_id, city_ids[], and city name strings)
        $rawCityIds = $request->input('city_ids', $request->input('city_id'));
        $cityIds = array_filter(array_map(intval(...), $this->normalizeArrayInput($rawCityIds)));

        $rawCityNames = $request->input('cities', $request->input('city'));
        $cityNames = $this->normalizeArrayInput($rawCityNames);
        $cityNames = array_values(array_filter(
            $cityNames,
            fn ($n): bool => ! in_array(strtolower($n), ['all cities', 'all', 'all_cities'], true)
        ));

        if ($cityIds !== [] && $cityNames !== []) {
            $query->where(function ($q) use ($cityIds, $cityNames, $col): void {
                $q->whereIn($col('city_id'), $cityIds)
                    ->orWhereHas('city', fn ($sub) => $sub->whereIn('name', $cityNames));
            });
        } elseif ($cityIds !== []) {
            $query->whereIn($col('city_id'), $cityIds);
        } elseif ($cityNames !== []) {
            $query->whereHas('city', fn ($q) => $q->whereIn('name', $cityNames));
        }

        // Salary type (supports single, array, comma-separated + Yearly/Monthly/Negotiable aliases)
        $salaryTypes = $this->expandSalaryTypeFilterValues($this->normalizeArrayInput($salaryType));
        if ($salaryTypes !== []) {
            $query->whereIn($col('salary_type'), $salaryTypes);
        }

        // Salary range filters (minimum and maximum)
        if ($request->filled('salary_min') && is_numeric($request->query('salary_min'))) {
            $salaryMin = (float) $request->query('salary_min');
            $query->where(function ($q) use ($salaryMin, $col): void {
                $q->where($col('salary_max'), '>=', $salaryMin)
                    ->orWhere(function ($sub) use ($salaryMin, $col): void {
                        $sub->whereNull($col('salary_max'))->where($col('salary_min'), '>=', $salaryMin);
                    });
            });
        }

        if ($request->filled('salary_max') && is_numeric($request->query('salary_max'))) {
            $salaryMax = (float) $request->query('salary_max');
            $query->where(function ($q) use ($salaryMax, $col): void {
                $q->where($col('salary_min'), '<=', $salaryMax)
                    ->orWhere(function ($sub) use ($salaryMax, $col): void {
                        $sub->whereNull($col('salary_min'))->where($col('salary_max'), '<=', $salaryMax);
                    });
            });
        }

        // Position filter
        $positions = $this->normalizeArrayInput($request->query('position'));
        if ($positions !== []) {
            $query->whereIn($col('position'), $positions);
        }

        // Level / Seniority filter (supports both `level` and legacy `experience_level` + new & legacy labels)
        $rawLevels = $this->normalizeArrayInput(
            $request->input('level', $request->input('experience_level'))
        );
        $levels = $this->expandLevelFilterValues($rawLevels);
        if ($levels !== []) {
            $query->whereIn($col('level'), $levels);
        }

        // Experience filter
        $experiences = $this->normalizeArrayInput($request->query('experience'));
        if ($experiences !== []) {
            $query->whereIn($col('experience'), $experiences);
        }

        // Industry / Company filter
        $rawIndustryIds = $request->input('industry_ids', $request->input('industry_id'));
        $industryIds = array_filter(array_map(intval(...), $this->normalizeArrayInput($rawIndustryIds)));
        if ($industryIds !== []) {
            $query->whereIn($col('industry_id'), $industryIds);
        }

        // Category & Sub-category (supports single, array, comma-separated;
        // when only `category` is passed, also match `sub_category` for grouped category selections)
        $categories = $this->normalizeArrayInput($category);
        $subCategories = $this->normalizeArrayInput($subCategory);

        if ($categories !== [] && $subCategories === []) {
            $query->where(function ($q) use ($categories, $col): void {
                $q->whereIn($col('category'), $categories)
                    ->orWhereIn($col('sub_category'), $categories);
            });
        } elseif ($categories !== []) {
            $query->whereIn($col('category'), $categories);
        }

        if ($subCategories !== []) {
            $query->whereIn($col('sub_category'), $subCategories);
        }

        return [
            'state_ids' => $stateIds,
            'city_ids' => $cityIds,
            'city_names' => $cityNames,
        ];
    }

    /**
     * Expand canonical/legacy job level filter values so filtering matches both new and historical posts.
     *
     * @param  string[]  $levels
     * @return string[]
     */
    private function expandLevelFilterValues(array $levels): array
    {
        if ($levels === []) {
            return [];
        }

        $buckets = [
            ["Entry-Level (Bachelor's Degree)", 'Entry-Level', 'Entry-level', 'entry_level', 'entry-level'],
            ["Mid-Level (Master's Degree)", 'Mid-Level', 'Mid-level', 'mid_level', 'mid-level'],
            ['Senior-Level (Doctorate)', 'Senior-Level', 'Senior-level', 'senior_level', 'senior-level'],
            ['Lab Director / Manager', 'Lead / Manager', 'Director', 'lead / manager', 'director', 'lead_manager'],
            ['Academic Department Lead', 'Lead / Manager', 'lead / manager'],
            ['Executive (e.g., Dean)', 'Executive (i.e., Dean)', 'Executive (ie Dean)', 'Executive', 'Executive-level', 'executive_level', 'executive-level', 'executive'],
        ];

        $expanded = [];
        foreach ($levels as $token) {
            $expanded[] = $token;
            $lower = strtolower(trim($token));
            foreach ($buckets as $bucket) {
                $bucketLower = array_map(strtolower(...), $bucket);
                if (in_array($lower, $bucketLower, true)) {
                    $expanded = array_merge($expanded, $bucket);
                }
            }
        }

        return array_values(array_unique($expanded));
    }

    /**
     * Expand canonical/legacy salary type filter values (e.g. Salary includes Yearly and Monthly).
     *
     * @param  string[]  $salaryTypes
     * @return string[]
     */
    private function expandSalaryTypeFilterValues(array $salaryTypes): array
    {
        if ($salaryTypes === []) {
            return [];
        }

        $map = [
            'salary' => ['Salary', 'salary', 'Yearly', 'yearly', 'Monthly', 'monthly'],
            'yearly' => ['Yearly', 'yearly', 'Salary', 'salary'],
            'monthly' => ['Monthly', 'monthly', 'Salary', 'salary'],
            'hourly' => ['Hourly', 'hourly'],
            'volunteer' => ['Volunteer', 'volunteer'],
            'other' => ['Other', 'other', 'Negotiable', 'negotiable'],
            'negotiable' => ['Negotiable', 'negotiable', 'Other', 'other'],
        ];

        $expanded = [];
        foreach ($salaryTypes as $type) {
            $expanded[] = $type;
            $norm = strtolower(trim($type));
            if (isset($map[$norm])) {
                $expanded = array_merge($expanded, $map[$norm]);
            }
        }

        return array_values(array_unique($expanded));
    }

    /**
     * Resolve state IDs and codes from request inputs (state_id, state_ids, code, codes, state_code, state_codes, state).
     *
     * @return array{state_ids: int[], has_filter: bool, requested_codes: string[]}
     */
    private function resolveStateFilter(Request $request): array
    {
        $rawStateIdInputs = $this->normalizeArrayInput(
            $request->input('state_ids', $request->input('state_id'))
        );

        $rawStateCodeInputs = $this->normalizeArrayInput(
            $request->input('state_codes', $request->input('state_code', $request->input('codes', $request->input('code', $request->input('state')))))
        );

        $rawCombined = array_merge($rawStateIdInputs, $rawStateCodeInputs);

        if ($rawCombined === []) {
            return [
                'state_ids' => [],
                'has_filter' => false,
                'requested_codes' => [],
            ];
        }

        $numericIds = [];
        $stringCodes = [];

        foreach ($rawCombined as $item) {
            if (is_numeric($item)) {
                $numericIds[] = (int) $item;
            } else {
                $trimmed = trim((string) $item);
                if ($trimmed !== '') {
                    $stringCodes[] = $trimmed;
                }
            }
        }

        $resolvedIds = $numericIds;

        if ($stringCodes !== []) {
            $upperCodes = array_map(strtoupper(...), $stringCodes);
            $lowerSlugs = array_map(strtolower(...), $stringCodes);

            $matchedIds = State::query()
                ->where(function ($q) use ($upperCodes, $lowerSlugs, $stringCodes): void {
                    $q->whereIn('code', $upperCodes)
                        ->orWhereIn('slug', $lowerSlugs)
                        ->orWhereIn('name', $stringCodes);
                })
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            $resolvedIds = array_merge($resolvedIds, $matchedIds);
        }

        return [
            'state_ids' => array_values(array_unique(array_filter($resolvedIds))),
            'has_filter' => true,
            'requested_codes' => array_values(array_unique(array_map(strtoupper(...), $stringCodes))),
        ];
    }

    /**
     * Helper to normalize input into an array of trimmed strings.
     */
    private function normalizeArrayInput(mixed $input): array
    {
        if (empty($input)) {
            return [];
        }

        if (is_array($input)) {
            $result = [];
            foreach ($input as $item) {
                if (is_string($item) && str_contains($item, ',')) {
                    $result = array_merge($result, explode(',', $item));
                } elseif (is_scalar($item)) {
                    $result[] = (string) $item;
                }
            }

            return array_values(array_filter(array_map(trim(...), $result), fn (string $val): bool => $val !== ''));
        }

        if (is_string($input)) {
            return array_values(array_filter(array_map(trim(...), explode(',', $input)), fn ($val): bool => $val !== ''));
        }

        return [(string) $input];
    }

    /**
     * Group formatted jobs by city, including selected cities that have 0 jobs.
     */
    private function groupJobsByCity(
        iterable $jobsCollection,
        array $formattedJobs,
        array $selectedCityIds = [],
        array $selectedCityNames = [],
        array $selectedStateIds = [],
        $baseQuery = null,
        int $perCityLimit = 0
    ): array {
        $formattedById = [];
        foreach ($formattedJobs as $job) {
            $formattedById[$job['id']] = $job;
        }

        $grouped = [];

        // 1. If specific city IDs were requested, initialize them in the exact requested order
        if ($selectedCityIds !== []) {
            $requestedCities = City::whereIn('id', $selectedCityIds)->pluck('name', 'id')->all();
            foreach ($selectedCityIds as $id) {
                if (isset($requestedCities[$id])) {
                    $name = $requestedCities[$id];
                    $grouped[$id] = [
                        'city_id' => (int) $id,
                        'city_name' => $name,
                        'title' => "{$name} Jobs",
                        'total' => 0,
                        'has_more' => false,
                        'jobs' => [],
                    ];
                }
            }
        } elseif ($selectedCityNames === [] && $selectedStateIds !== []) {
            // When "All Cities" is selected for a state, include all cities of that state
            $stateCities = City::whereIn('state_id', $selectedStateIds)->orderBy('name')->pluck('name', 'id')->all();
            foreach ($stateCities as $id => $name) {
                $grouped[$id] = [
                    'city_id' => (int) $id,
                    'city_name' => $name,
                    'title' => "{$name} Jobs",
                    'total' => 0,
                    'has_more' => false,
                    'jobs' => [],
                ];
            }
        }

        // 2. If specific city names were requested, initialize them too
        foreach ($selectedCityNames as $name) {
            $key = 'name_'.strtolower($name);
            $grouped[$key] ??= [
                'city_id' => null,
                'city_name' => $name,
                'title' => "{$name} Jobs",
                'total' => 0,
                'has_more' => false,
                'jobs' => [],
            ];
        }

        // 3. Populate jobs into their corresponding city groups
        foreach ($jobsCollection as $job) {
            $cId = $job->city_id ?? 0;
            $cName = $job->city?->name ?? 'Other';
            $targetKey = isset($grouped[$cId])
                ? $cId
                : (isset($grouped['name_'.strtolower($cName)]) ? 'name_'.strtolower($cName) : $cId);

            $grouped[$targetKey] ??= [
                'city_id' => $job->city_id,
                'city_name' => $cName,
                'title' => $cName !== 'Other' ? "{$cName} Jobs" : 'Other Jobs',
                'total' => 0,
                'has_more' => false,
                'jobs' => [],
            ];

            if (isset($formattedById[$job->id])) {
                $grouped[$targetKey]['jobs'][] = $formattedById[$job->id];
            }
        }

        // 4. Calculate real database totals per city and has_more indicator for Show All support
        $cityTotals = [];
        if ($baseQuery !== null) {
            try {
                $cityTotals = (clone $baseQuery)
                    ->reorder()
                    ->groupBy('city_id')
                    ->selectRaw('city_id, count(*) as aggregate_total')
                    ->pluck('aggregate_total', 'city_id')
                    ->all();
            } catch (\Throwable) {
                $cityTotals = [];
            }
        }

        foreach ($grouped as &$group) {
            $cId = $group['city_id'];
            if ($cId !== null && isset($cityTotals[$cId])) {
                $group['total'] = (int) $cityTotals[$cId];
            } else {
                $group['total'] = count($group['jobs']);
            }

            if ($perCityLimit > 0 && count($group['jobs']) > $perCityLimit) {
                $group['jobs'] = array_slice($group['jobs'], 0, $perCityLimit);
            }

            $group['has_more'] = $group['total'] > count($group['jobs']);
        }
        unset($group);

        return array_values($grouped);
    }
}
