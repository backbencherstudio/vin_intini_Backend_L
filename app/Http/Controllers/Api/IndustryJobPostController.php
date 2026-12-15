<?php

namespace App\Http\Controllers\Api;

use App\Enums\IndustryJobPostStatus;
use App\Enums\PlanType;
use App\Http\Controllers\Controller;
use App\Http\Resources\IndustryJobCardResource;
use App\Http\Resources\IndustryJobPostResource;
use App\Models\IndustryJobApplication;
use App\Models\IndustryJobPost;
use App\Models\IndustryJobPostLike;
use App\Models\IndustryJobPostSave;
use App\Models\IndustryJobPostView;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class IndustryJobPostController extends Controller
{
    /**
     * Industry job post list for the authenticated creator (excluding archive).
     */
    public function myJobs(Request $request): JsonResponse
    {
        return $this->getCreatorJobs($request, false);
    }

    /**
     * Industry job post list for the authenticated creator (archived only).
     */
    public function myArchivedJobs(Request $request): JsonResponse
    {
        return $this->getCreatorJobs($request, true);
    }

    /**
     * Shared query and response builder for creator's active and archived jobs.
     */
    private function getCreatorJobs(Request $request, bool $isArchived): JsonResponse
    {
        $currentUser = auth('api')->user();

        if (! $currentUser) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $jobId = trim((string) $request->query('job_id', ''));
        $search = trim((string) $request->query('search', ''));
        $rawStatus = $request->query('status');
        $networkType = $request->query('network_type');
        $workMode = $request->query('work_mode');
        $employmentOffering = $request->query('employment_offering');
        $employmentType = $request->query('employment_type');
        $category = $request->query('category');
        $subCategory = $request->query('sub_category');
        $stateId = $request->filled('state_id') ? $request->integer('state_id') : null;
        $cityId = $request->filled('city_id') ? $request->integer('city_id') : null;

        $page = max($request->integer('current_page', 1), 1);
        $limit = min(max($request->integer('limit', 10), 1), 100);

        $userIndustryId = $currentUser->industry?->id;
        $scopeOwnership = function (Builder $q) use ($currentUser, $userIndustryId): void {
            $q->where('created_by', $currentUser->id);
            if ($userIndustryId) {
                $q->orWhere('industry_id', $userIndustryId);
            }
        };

        // JIT auto-sync: Automatically update past-deadline published jobs to expired in DB
        IndustryJobPost::where($scopeOwnership)
            ->where('status', IndustryJobPostStatus::PUBLISHED->value)
            ->whereNotNull('announcement_end_date')
            ->whereDate('announcement_end_date', '<', today())
            ->update(['status' => IndustryJobPostStatus::EXPIRED]);

        $baseQuery = IndustryJobPost::query()->where($scopeOwnership);

        if ($isArchived) {
            $baseQuery->where('status', IndustryJobPostStatus::ARCHIVE->value);
        } else {
            $baseQuery->where('status', '!=', IndustryJobPostStatus::ARCHIVE->value);
        }

        $totalJobsCount = (clone $baseQuery)->count();

        // 1. Specific Job ID Filter
        if ($jobId !== '') {
            $baseQuery->where('job_id', $jobId);
        }

        // 2. Global Text Search
        if ($search !== '') {
            $baseQuery->where(function (Builder $q) use ($search): void {
                $q->where('job_title', 'LIKE', "%{$search}%")
                    ->orWhere('job_id', $search)
                    ->orWhere('position', 'LIKE', "%{$search}%");
            });
        }

        // 3. Status Filters (only for active jobs)
        $statuses = [];
        if (! $isArchived && ! empty($rawStatus)) {
            $statuses = is_array($rawStatus)
                ? array_filter(array_map(trim(...), $rawStatus))
                : array_filter(array_map(trim(...), explode(',', (string) $rawStatus)));

            if ($statuses !== []) {
                $baseQuery->where(function (Builder $q) use ($statuses): void {
                    $hasScheduled = in_array('scheduled', $statuses, true);
                    $hasPublished = in_array('published', $statuses, true) || in_array('active', $statuses, true);
                    $otherStatuses = array_diff($statuses, ['scheduled', 'published', 'active']);

                    $first = true;
                    if ($hasScheduled) {
                        $q->where(function (Builder $sq): void {
                            $sq->where('status', IndustryJobPostStatus::PUBLISHED->value)
                                ->whereNotNull('announcement_start_date')
                                ->whereDate('announcement_start_date', '>', today());
                        });
                        $first = false;
                    }

                    if ($hasPublished) {
                        $method = $first ? 'where' : 'orWhere';
                        $q->{$method}(function (Builder $sq): void {
                            $sq->where('status', IndustryJobPostStatus::PUBLISHED->value)
                                ->where(function (Builder $dateQ): void {
                                    $dateQ->whereNull('announcement_start_date')
                                        ->orWhereDate('announcement_start_date', '<=', today());
                                });
                        });
                        $first = false;
                    }

                    if ($otherStatuses !== []) {
                        $method = $first ? 'whereIn' : 'orWhereIn';
                        $q->{$method}('status', array_values($otherStatuses));
                    }
                });
            }
        }

        // 4. Dropdown / Attribute Filters
        if (! empty($networkType)) {
            $baseQuery->where('network_type', $networkType);
        }
        if (! empty($workMode)) {
            $baseQuery->where('work_mode', $workMode);
        }
        if (! empty($employmentOffering)) {
            $baseQuery->where('employment_offering', $employmentOffering);
        }
        if (! empty($employmentType)) {
            $baseQuery->where('employment_type', $employmentType);
        }
        if (! empty($category)) {
            is_array($category) ? $baseQuery->whereIn('category', $category) : $baseQuery->where('category', $category);
        }
        if (! empty($subCategory)) {
            is_array($subCategory) ? $baseQuery->whereIn('sub_category', $subCategory) : $baseQuery->where('sub_category', $subCategory);
        }

        // 5. Location Filters
        if (! empty($stateId)) {
            $baseQuery->where('state_id', $stateId);
        }
        if (! empty($cityId)) {
            $baseQuery->where('city_id', $cityId);
        }

        $paginated = $baseQuery->with([
            'industry:id,created_by,name,logo',
            'state:id,name',
            'city:id,name',
        ])
            ->withCount('applications')
            ->latest('id')
            ->paginate($limit, ['*'], 'page', $page);

        $formattedData = IndustryJobCardResource::collection($paginated->getCollection())->resolve();

        $filters = [
            'job_id' => $jobId !== '' ? $jobId : null,
            'search' => $search !== '' ? $search : null,
            'network_type' => $networkType ?: null,
            'work_mode' => $workMode ?: null,
            'employment_offering' => $employmentOffering ?: null,
            'employment_type' => $employmentType ?: null,
            'category' => $category ?: null,
            'sub_category' => $subCategory ?: null,
            'state_id' => $stateId,
            'city_id' => $cityId,
        ];

        if (! $isArchived) {
            $filters['status'] = $statuses !== [] ? (count($statuses) === 1 ? reset($statuses) : $statuses) : null;
        }

        $emptyMessage = $isArchived ? 'No archived jobs found.' : 'No jobs found matching your criteria.';
        $successMessage = $isArchived ? 'Archived job posts retrieved successfully.' : 'Your job posts retrieved successfully.';

        return response()->json([
            'success' => true,
            'message' => $paginated->isEmpty() ? $emptyMessage : $successMessage,
            'status' => 'success',
            'total_jobs' => $totalJobsCount,
            'data' => $formattedData,
            'stats' => [
                'total_jobs' => $totalJobsCount,
                'filtered_jobs' => $paginated->total(),
            ],
            'total' => $paginated->total(),
            'limit' => $paginated->perPage(),
            'current_page' => $paginated->currentPage(),
            'total_page' => $paginated->lastPage(),
            'last_page' => $paginated->lastPage(),
            'filters' => $filters,
        ], 200);
    }

    /**
     * Display a specific job post details.
     */
    public function show(string|int $identifier): JsonResponse
    {
        $query = IndustryJobPost::with([
            'industry',
            'state:id,name',
            'city:id,name',
            'creator:id,first_name,last_name,username,profile_image',
        ])->withCount('applications');

        if (is_numeric($identifier)) {
            $jobPost = $query->where(function (Builder $q) use ($identifier): void {
                $q->where('id', (int) $identifier)->orWhere('job_id', (string) $identifier);
            })->first();
        } else {
            $jobPost = $query->where(function (Builder $q) use ($identifier): void {
                $q->where('slug', $identifier)->orWhere('job_id', $identifier);
            })->first();
        }

        if (! $jobPost) {
            return response()->json([
                'success' => false,
                'message' => 'Job post not found.',
            ], 404);
        }

        $currentUser = auth('api')->user();
        $isCreator = $currentUser && (
            ((int) $jobPost->created_by === (int) $currentUser->id)
            || ($jobPost->industry && (int) $jobPost->industry->created_by === (int) $currentUser->id)
            || ($currentUser->industry && (int) $jobPost->industry_id === (int) $currentUser->industry->id)
        );
        $isAdmin = $currentUser && method_exists($currentUser, 'hasRole') && ($currentUser->hasRole('admin') || $currentUser->hasRole('super-admin'));

        // JIT auto-sync: If deadline has passed, update DB status to expired
        $currentStatusEnum = $jobPost->status instanceof \BackedEnum ? $jobPost->status : IndustryJobPostStatus::tryFrom((string) $jobPost->status);
        if ($currentStatusEnum === IndustryJobPostStatus::PUBLISHED
            && $jobPost->announcement_end_date
            && $jobPost->announcement_end_date->copy()->endOfDay()->isPast()) {
            $jobPost->update(['status' => IndustryJobPostStatus::EXPIRED]);
            $jobPost->refresh();
        }

        $currentStatus = $jobPost->status instanceof \BackedEnum ? $jobPost->status->value : (string) $jobPost->status;

        // Security check: Only creators and admins can view private/draft/rejected jobs.
        // Published, Expired, Archived, Paused, and Closed jobs can be viewed (e.g. by users who saved or applied).
        $allowedPublicStatuses = [
            IndustryJobPostStatus::PUBLISHED->value,
            IndustryJobPostStatus::EXPIRED->value,
            IndustryJobPostStatus::ARCHIVE->value,
            IndustryJobPostStatus::PAUSED->value,
            IndustryJobPostStatus::CLOSED->value,
        ];

        // Jobs of suspended or closed owners are hidden from other members.
        $isOwnerVisible = $jobPost->industry_id !== null
            ? ($jobPost->industry?->isVisibleToMembers() ?? false)
            : ($jobPost->creator?->isVisibleToMembers() ?? false);

        if (! $isCreator && ! $isAdmin && (! $isOwnerVisible || ! in_array($currentStatus, $allowedPublicStatuses, true))) {
            return response()->json([
                'success' => false,
                'message' => 'Job post not found.',
            ], 404);
        }

        // Increment unique views (excluding creator)
        if (! $isCreator) {
            $ip = request()->ip();

            $viewCriteria = [
                'industry_job_post_id' => $jobPost->id,
                'user_id' => $currentUser?->id,
            ];

            if (! $currentUser) {
                $viewCriteria['ip_address'] = $ip;
            }

            $view = IndustryJobPostView::firstOrCreate(
                $viewCriteria,
                ['ip_address' => $ip]
            );

            if ($view->wasRecentlyCreated) {
                $jobPost->increment('views_count');
            }
        }

        return response()->json([
            'success' => true,
            'data' => (new IndustryJobPostResource($jobPost, currentUser: $currentUser))->resolve(),
        ]);
    }

    /**
     * Store a new industry job post.
     */
    public function store(Request $request): JsonResponse
    {
        $user = auth('api')->user();

        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        // Verify active Pro Industry subscription & company profile
        if (($accessError = $this->validateIndustryAccess($user)) instanceof JsonResponse) {
            return $accessError;
        }

        $industry = $user->industry;

        $isDraft = $request->input('status') === 'draft' || $request->input('action') === 'draft';
        $validated = $this->validateJobPost($request, $isDraft);

        $tags = $this->formatTags($validated['tags'] ?? null);
        $uniqueJobId = $this->generateUniqueJobId((int) $industry->id);
        $slug = Str::slug($validated['job_title']).'-'.$uniqueJobId;

        $startDate = $validated['announcement_start_date'] ?? $validated['start_date'] ?? null;
        $endDate = $validated['announcement_end_date'] ?? $validated['end_date'] ?? null;

        if (! $isDraft && ! empty($endDate)) {
            $parsedEnd = Carbon::parse($endDate)->endOfDay();
            if ($parsedEnd->isPast()) {
                return response()->json([
                    'success' => false,
                    'message' => 'The announcement end date must be today or a future date to publish this job.',
                    'errors' => [
                        'end_date' => ['The application deadline has passed. Please select a future date to publish this job.'],
                        'announcement_end_date' => ['The application deadline has passed. Please select a future date to publish this job.'],
                    ],
                ], 422);
            }
        }

        $jobPost = IndustryJobPost::create([
            'job_id' => $uniqueJobId,
            'industry_id' => $industry->id,
            'created_by' => $user->id,
            'job_title' => $validated['job_title'],
            'slug' => $slug,
            'position' => $validated['position'] ?? null,
            'category' => $validated['category'] ?? null,
            'sub_category' => $validated['sub_category'] ?? null,
            'job_description' => $validated['job_description'] ?? null,
            'network_type' => $validated['network_type'] ?? null,
            'employment_offering' => $validated['employment_offering'] ?? null,
            'work_mode' => $validated['work_mode'] ?? null,
            'employment_type' => $validated['employment_type'] ?? null,
            'level' => $validated['level'] ?? null,
            'experience' => $validated['experience'] ?? null,
            'state_id' => $validated['state_id'] ?? null,
            'city_id' => $validated['city_id'] ?? null,
            'email' => $validated['email'] ?? null,
            'phone_number' => $validated['phone_number'] ?? null,
            'website' => $validated['website'] ?? null,
            'salary_min' => $this->isNonMonetarySalaryType($validated['salary_type'] ?? null) ? null : ($validated['salary_min'] ?? null),
            'salary_max' => $this->isNonMonetarySalaryType($validated['salary_type'] ?? null) ? null : ($validated['salary_max'] ?? null),
            'salary_type' => $this->normalizeSalaryType($validated['salary_type'] ?? null),
            'location_url' => $validated['location_url'] ?? null,
            'announcement_start_date' => $startDate,
            'announcement_end_date' => $endDate,
            'tags' => $tags,
            'information_confirmed' => ! $isDraft,
            'status' => $isDraft ? IndustryJobPostStatus::DRAFT : IndustryJobPostStatus::PUBLISHED,
            'submitted_at' => $isDraft ? null : now(),
        ]);

        $jobPost->load(['state:id,name', 'city:id,name', 'industry', 'creator:id,first_name,last_name,username,profile_image']);

        return response()->json([
            'success' => true,
            'message' => $isDraft ? 'Job post saved as draft successfully.' : 'Job post has been published successfully.',
            'data' => (new IndustryJobPostResource($jobPost, currentUser: $user))->resolve(),
        ], 201);
    }

    /**
     * Update an existing industry job post.
     */
    public function update(Request $request, int|string $id): JsonResponse
    {
        $user = auth('api')->user();

        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $jobPost = IndustryJobPost::find($id);

        if (! $jobPost) {
            return response()->json(['success' => false, 'message' => 'Job post not found.'], 404);
        }

        $isCreator = ((int) $jobPost->created_by === (int) $user->id)
            || ($jobPost->industry && (int) $jobPost->industry->created_by === (int) $user->id)
            || ($user->industry && (int) $jobPost->industry_id === (int) $user->industry->id);
        $isAdmin = method_exists($user, 'hasRole') && ($user->hasRole('admin') || $user->hasRole('super-admin'));

        if (! $isCreator && ! $isAdmin) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to update this job post.',
            ], 403);
        }

        $currentStatus = $jobPost->status instanceof \BackedEnum ? $jobPost->status->value : (string) $jobPost->status;
        if ($currentStatus === IndustryJobPostStatus::REJECTED->value) {
            return response()->json([
                'success' => false,
                'message' => 'This job post has been rejected and cannot be updated.',
            ], 422);
        }

        // Verify active Pro Industry subscription & company profile
        if (($accessError = $this->validateIndustryAccess($user)) instanceof JsonResponse) {
            return $accessError;
        }

        $isDraft = $request->input('status') === 'draft' || $request->input('action') === 'draft';
        $validated = $this->validateJobPost($request, $isDraft);

        $tags = $this->formatTags($validated['tags'] ?? $jobPost->tags);

        $slug = ($jobPost->job_title !== $validated['job_title'] || empty($jobPost->slug))
            ? Str::slug($validated['job_title']).'-'.$jobPost->job_id
            : $jobPost->slug;

        $startDate = array_key_exists('announcement_start_date', $validated)
            ? $validated['announcement_start_date']
            : (array_key_exists('start_date', $validated) ? $validated['start_date'] : $jobPost->announcement_start_date);

        $endDate = array_key_exists('announcement_end_date', $validated)
            ? $validated['announcement_end_date']
            : (array_key_exists('end_date', $validated) ? $validated['end_date'] : $jobPost->announcement_end_date);

        $currentStatusEnum = $jobPost->status instanceof \BackedEnum ? $jobPost->status : IndustryJobPostStatus::tryFrom((string) $jobPost->status);

        $isDeadlinePast = false;
        if (! empty($endDate)) {
            $parsedEnd = Carbon::parse($endDate)->endOfDay();
            $isDeadlinePast = $parsedEnd->isPast();
        }

        if (in_array($currentStatusEnum, [IndustryJobPostStatus::PAUSED, IndustryJobPostStatus::CLOSED], true)) {
            // Editing details must not reopen a paused/closed job; that only happens via the /status endpoint.
            $newStatus = $currentStatusEnum;
        } elseif ($isDraft) {
            $newStatus = IndustryJobPostStatus::DRAFT;
        } elseif ($isDeadlinePast) {
            // Deadline has passed: allow updating job info, but DO NOT PUBLISH.
            // If it was already archive, keep archive; otherwise mark as expired.
            $newStatus = ($currentStatusEnum === IndustryJobPostStatus::ARCHIVE)
                ? IndustryJobPostStatus::ARCHIVE
                : IndustryJobPostStatus::EXPIRED;
        } else {
            // Deadline is valid (today or in future, or not specified):
            // If the job was expired, extending the deadline to a future date publishes it!
            if ($currentStatusEnum === IndustryJobPostStatus::ARCHIVE && ! $request->has('status')) {
                $newStatus = IndustryJobPostStatus::ARCHIVE;
            } else {
                $newStatus = IndustryJobPostStatus::PUBLISHED;
            }
        }

        $isNowPublished = $newStatus === IndustryJobPostStatus::PUBLISHED;

        $jobPost->update([
            'slug' => $slug,
            'job_title' => $validated['job_title'] ?? $jobPost->job_title,
            'position' => array_key_exists('position', $validated) ? $validated['position'] : $jobPost->position,
            'category' => array_key_exists('category', $validated) ? $validated['category'] : $jobPost->category,
            'sub_category' => array_key_exists('sub_category', $validated) ? $validated['sub_category'] : $jobPost->sub_category,
            'job_description' => array_key_exists('job_description', $validated) ? $validated['job_description'] : $jobPost->job_description,
            'work_mode' => array_key_exists('work_mode', $validated) ? $validated['work_mode'] : $jobPost->work_mode,
            'employment_type' => array_key_exists('employment_type', $validated) ? $validated['employment_type'] : $jobPost->employment_type,
            'level' => array_key_exists('level', $validated) ? $validated['level'] : $jobPost->level,
            'experience' => array_key_exists('experience', $validated) ? $validated['experience'] : $jobPost->experience,
            'state_id' => array_key_exists('state_id', $validated) ? $validated['state_id'] : $jobPost->state_id,
            'city_id' => array_key_exists('city_id', $validated) ? $validated['city_id'] : $jobPost->city_id,
            'email' => array_key_exists('email', $validated) ? $validated['email'] : $jobPost->email,
            'phone_number' => array_key_exists('phone_number', $validated) ? $validated['phone_number'] : $jobPost->phone_number,
            'website' => array_key_exists('website', $validated) ? $validated['website'] : $jobPost->website,
            'salary_min' => (array_key_exists('salary_type', $validated) && $this->isNonMonetarySalaryType($validated['salary_type'])) ? null : (array_key_exists('salary_min', $validated) ? $validated['salary_min'] : $jobPost->salary_min),
            'salary_max' => (array_key_exists('salary_type', $validated) && $this->isNonMonetarySalaryType($validated['salary_type'])) ? null : (array_key_exists('salary_max', $validated) ? $validated['salary_max'] : $jobPost->salary_max),
            'salary_type' => array_key_exists('salary_type', $validated) ? $this->normalizeSalaryType($validated['salary_type']) : $jobPost->salary_type,
            'location_url' => array_key_exists('location_url', $validated) ? $validated['location_url'] : $jobPost->location_url,
            'employment_offering' => array_key_exists('employment_offering', $validated) ? $validated['employment_offering'] : $jobPost->employment_offering,
            'network_type' => array_key_exists('network_type', $validated) ? $validated['network_type'] : $jobPost->network_type,
            'tags' => array_key_exists('tags', $validated) ? $tags : $jobPost->tags,
            'announcement_start_date' => $startDate,
            'announcement_end_date' => $endDate,
            'information_confirmed' => ! $isDraft,
            'status' => $newStatus,
            'submitted_at' => ($currentStatusEnum === IndustryJobPostStatus::DRAFT && $isNowPublished) ? now() : $jobPost->submitted_at,
            'reviewed_at' => $isNowPublished ? now() : $jobPost->reviewed_at,
        ]);

        $jobPost->load(['state:id,name', 'city:id,name', 'industry', 'creator:id,first_name,last_name,username,profile_image']);

        $message = 'Job post updated successfully.';
        if (in_array($newStatus, [IndustryJobPostStatus::PAUSED, IndustryJobPostStatus::CLOSED], true)) {
            $message = "Job details updated successfully. The job post remains {$newStatus->value}.";
        } elseif ($newStatus === IndustryJobPostStatus::EXPIRED) {
            $message = 'Job details updated successfully. The job post remains expired because the application deadline has passed.';
        } elseif ($newStatus === IndustryJobPostStatus::PUBLISHED && $currentStatusEnum === IndustryJobPostStatus::EXPIRED) {
            $message = 'Job details updated and published successfully with the extended deadline.';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => (new IndustryJobPostResource($jobPost, currentUser: $user))->resolve(),
        ]);
    }

    /**
     * Delete an industry job post.
     */
    public function destroy(int|string $id): JsonResponse
    {
        $user = auth('api')->user();

        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $jobPost = IndustryJobPost::find($id);

        if (! $jobPost) {
            return response()->json(['success' => false, 'message' => 'Job post not found.'], 404);
        }

        $isAdmin = method_exists($user, 'hasRole') && ($user->hasRole('admin') || $user->hasRole('super-admin'));
        $isCreator = ((int) $jobPost->created_by === (int) $user->id)
            || ($jobPost->industry && (int) $jobPost->industry->created_by === (int) $user->id)
            || ($user->industry && (int) $jobPost->industry_id === (int) $user->industry->id);

        if (! $isCreator && ! $isAdmin) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to delete this job post.',
            ], 403);
        }

        // Prevent permanent data loss of candidate submissions: if applications exist, archive rather than hard deleting
        if ($jobPost->applications()->exists()) {
            $jobPost->update(['status' => IndustryJobPostStatus::ARCHIVE]);

            return response()->json([
                'success' => true,
                'message' => 'Job post has active applications and has been archived to preserve candidate application records.',
            ]);
        }

        $jobPost->delete();

        return response()->json([
            'success' => true,
            'message' => 'Job post deleted successfully.',
        ]);
    }

    /**
     * Update job post status (creator or admin).
     */
    public function updateStatus(Request $request, int|string $id): JsonResponse
    {
        $user = auth('api')->user();

        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $jobPost = IndustryJobPost::find($id);

        if (! $jobPost) {
            return response()->json(['success' => false, 'message' => 'Job post not found.'], 404);
        }

        $isAdmin = method_exists($user, 'hasRole') && ($user->hasRole('admin') || $user->hasRole('super-admin'));
        $isCreator = ((int) $jobPost->created_by === (int) $user->id)
            || ($jobPost->industry && (int) $jobPost->industry->created_by === (int) $user->id)
            || ($user->industry && (int) $jobPost->industry_id === (int) $user->industry->id);

        if (! $isAdmin && ! $isCreator) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to update the status of this job post.',
            ], 403);
        }

        $currentStatus = $jobPost->status instanceof \BackedEnum ? $jobPost->status->value : (string) $jobPost->status;
        if (! $isAdmin && $currentStatus === IndustryJobPostStatus::REJECTED->value) {
            return response()->json([
                'success' => false,
                'message' => 'This job post has been rejected by an administrator. Industry partners cannot change its status.',
            ], 403);
        }

        $allowedStatuses = $isAdmin
            ? ['draft', 'published', 'rejected', 'archive', 'expired', 'paused', 'closed']
            : ['draft', 'published', 'archive', 'expired', 'paused', 'closed'];

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in($allowedStatuses)],
            'announcement_start_date' => ['nullable', 'date'],
            'announcement_end_date' => ['nullable', 'date'],
            'rejection_reason' => [
                'required_if:status,rejected',
                'nullable',
                'string',
                'max:1000',
            ],
        ], [
            'rejection_reason.required_if' => 'A rejection reason is required when rejecting a job post.',
        ]);

        $newStatus = $validated['status'];

        // Prevent publishing or altering incomplete drafts directly from status update
        if ($currentStatus === IndustryJobPostStatus::DRAFT->value && $newStatus === IndustryJobPostStatus::PUBLISHED->value) {
            return response()->json([
                'success' => false,
                'message' => 'Draft jobs cannot be activated directly. Please edit the job to complete all required steps and publish.',
            ], 422);
        }

        if ($currentStatus === IndustryJobPostStatus::DRAFT->value && in_array($newStatus, ['paused', 'closed', 'expired'], true)) {
            return response()->json([
                'success' => false,
                'message' => "Draft jobs cannot be set to {$newStatus}. Only published jobs can be {$newStatus}.",
            ], 422);
        }

        // Enforce subscription & company profile check if a creator attempts to publish
        if (! $isAdmin && $newStatus === IndustryJobPostStatus::PUBLISHED->value) {
            if (($accessError = $this->validateIndustryAccess($user)) instanceof JsonResponse) {
                return $accessError;
            }
        }

        $updateData = [
            'status' => $newStatus,
        ];

        if (array_key_exists('announcement_start_date', $validated)) {
            $updateData['announcement_start_date'] = $validated['announcement_start_date'];
            $jobPost->announcement_start_date = $validated['announcement_start_date'];
        }
        if (array_key_exists('announcement_end_date', $validated)) {
            $updateData['announcement_end_date'] = $validated['announcement_end_date'];
            $jobPost->announcement_end_date = $validated['announcement_end_date'];
        }

        if ($newStatus === IndustryJobPostStatus::REJECTED->value) {
            $updateData['rejection_reason'] = $validated['rejection_reason'];
            $updateData['reviewed_at'] = now();
        } elseif ($newStatus === IndustryJobPostStatus::PUBLISHED->value) {
            $endDate = $jobPost->announcement_end_date ? Carbon::parse($jobPost->announcement_end_date)->endOfDay() : null;
            if ($endDate && $endDate->isPast()) {
                return response()->json([
                    'success' => false,
                    'message' => 'This job deadline has passed. To republish or activate it, please update the application end date to a future date.',
                    'errors' => [
                        'announcement_end_date' => ['The application deadline has passed. Please update the end date to a future date to publish this job.'],
                    ],
                ], 422);
            }

            $updateData['rejection_reason'] = null;
            $updateData['reviewed_at'] = now();

            // If the job had a future start date (was scheduled) and is now manually published, make it live today
            $startDate = $jobPost->announcement_start_date ? Carbon::parse($jobPost->announcement_start_date)->startOfDay() : null;
            if ($startDate && $startDate->isFuture() && ! array_key_exists('announcement_start_date', $validated)) {
                $updateData['announcement_start_date'] = now()->toDateString();
            }

            $currentStatusEnum = $jobPost->status instanceof \BackedEnum ? $jobPost->status : IndustryJobPostStatus::tryFrom((string) $jobPost->status);
            if ($currentStatusEnum === IndustryJobPostStatus::DRAFT) {
                $updateData['submitted_at'] = now();
                $updateData['information_confirmed'] = true;
            }
        }

        $jobPost->update($updateData);

        return response()->json([
            'success' => true,
            'message' => "Job post status updated to {$newStatus} successfully.",
            'data' => [
                'id' => $jobPost->id,
                'job_id' => $jobPost->job_id,
                'status' => $jobPost->status instanceof \BackedEnum ? $jobPost->status->value : $jobPost->status,
                'rejection_reason' => $jobPost->rejection_reason,
                'reviewed_at' => optional($jobPost->reviewed_at)?->toDateTimeString(),
                'updated_at' => optional($jobPost->updated_at)?->toDateTimeString(),
            ],
        ]);
    }

    /**
     * Toggle like status on a job post.
     */
    public function toggleLike(int|string $id): JsonResponse
    {
        $user = auth('api')->user();
        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $jobPost = IndustryJobPost::find($id);
        if (! $jobPost) {
            return response()->json(['success' => false, 'message' => 'Job post not found.'], 404);
        }

        return DB::transaction(function () use ($jobPost, $user) {
            $like = $jobPost->likes()->where('user_id', $user->id)->first();

            if ($like) {
                $like->delete();
                IndustryJobPost::where('id', $jobPost->id)
                    ->where('likes_count', '>', 0)
                    ->decrement('likes_count');
                $isLiked = false;
                $message = 'Job unliked successfully.';
            } else {
                $jobPost->likes()->firstOrCreate(['user_id' => $user->id]);
                $jobPost->increment('likes_count');
                $isLiked = true;
                $message = 'Job liked successfully.';
            }

            return response()->json([
                'success' => true,
                'message' => $message,
                'is_liked' => $isLiked,
                'likes_count' => (int) $jobPost->fresh()->likes_count,
            ]);
        });
    }

    /**
     * Toggle save status on a job post.
     */
    public function toggleSave(int|string $id): JsonResponse
    {
        $user = auth('api')->user();
        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $jobPost = IndustryJobPost::find($id);
        if (! $jobPost) {
            return response()->json(['success' => false, 'message' => 'Job post not found.'], 404);
        }

        return DB::transaction(function () use ($jobPost, $user) {
            $save = $jobPost->saves()->where('user_id', $user->id)->first();

            if ($save) {
                $save->delete();
                $isSaved = false;
                $message = 'Job removed from saved list.';
            } else {
                $jobPost->saves()->firstOrCreate(['user_id' => $user->id]);
                $isSaved = true;
                $message = 'Job saved successfully.';
            }

            return response()->json([
                'success' => true,
                'message' => $message,
                'is_saved' => $isSaved,
            ]);
        });
    }

    /**
     * Retrieve saved jobs for current user (ordered by save date).
     */
    public function savedJobs(Request $request): JsonResponse
    {
        $currentUser = auth('api')->user();
        if (! $currentUser) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $limit = min(max($request->integer('limit', 10), 1), 100);
        $search = trim((string) $request->query('search', ''));
        $jobId = trim((string) $request->query('job_id', ''));
        $rawStatus = $request->query('status');
        $networkType = $request->query('network_type');
        $workMode = $request->query('work_mode');
        $employmentOffering = $request->query('employment_offering');
        $employmentType = $request->query('employment_type');
        $category = $request->query('category');
        $subCategory = $request->query('sub_category');
        $stateId = $request->filled('state_id') ? $request->integer('state_id') : null;
        $cityId = $request->filled('city_id') ? $request->integer('city_id') : null;

        // JIT auto-sync: Automatically update past-deadline published jobs to expired in DB
        IndustryJobPost::where('status', IndustryJobPostStatus::PUBLISHED->value)
            ->whereNotNull('announcement_end_date')
            ->whereDate('announcement_end_date', '<', today())
            ->update(['status' => IndustryJobPostStatus::EXPIRED]);

        $query = IndustryJobPostSave::query()
            ->where('industry_job_post_saves.user_id', $currentUser->id)
            ->join('industry_job_posts', 'industry_job_post_saves.industry_job_post_id', '=', 'industry_job_posts.id')
            ->select('industry_job_post_saves.*');

        // 1. Specific Job ID Filter
        if ($jobId !== '') {
            $query->where('industry_job_posts.job_id', $jobId);
        }

        // 2. Global Text Search (job_title, job_id, position, or company name)
        if ($search !== '') {
            $query->where(function (Builder $q) use ($search): void {
                $q->where('industry_job_posts.job_title', 'LIKE', "%{$search}%")
                    ->orWhere('industry_job_posts.job_id', 'LIKE', "%{$search}%")
                    ->orWhere('industry_job_posts.position', 'LIKE', "%{$search}%")
                    ->orWhereHas('jobPost.industry', function ($sub) use ($search): void {
                        $sub->where('name', 'LIKE', "%{$search}%");
                    });
            });
        }

        // 3. Status Filter
        if (! empty($rawStatus)) {
            $statuses = is_array($rawStatus)
                ? array_filter(array_map(trim(...), $rawStatus))
                : array_filter(array_map(trim(...), explode(',', (string) $rawStatus)));

            if ($statuses !== []) {
                $query->whereIn('industry_job_posts.status', $statuses);
            }
        }

        // 4. Attribute Filters
        if (! empty($networkType)) {
            $query->where('industry_job_posts.network_type', $networkType);
        }
        if (! empty($workMode)) {
            $query->where('industry_job_posts.work_mode', $workMode);
        }
        if (! empty($employmentOffering)) {
            $query->where('industry_job_posts.employment_offering', $employmentOffering);
        }
        if (! empty($employmentType)) {
            $query->where('industry_job_posts.employment_type', $employmentType);
        }
        if (! empty($category)) {
            is_array($category)
                ? $query->whereIn('industry_job_posts.category', $category)
                : $query->where('industry_job_posts.category', $category);
        }
        if (! empty($subCategory)) {
            is_array($subCategory)
                ? $query->whereIn('industry_job_posts.sub_category', $subCategory)
                : $query->where('industry_job_posts.sub_category', $subCategory);
        }

        // 5. Location Filters
        if (! empty($stateId)) {
            $query->where('industry_job_posts.state_id', $stateId);
        }
        if (! empty($cityId)) {
            $query->where('industry_job_posts.city_id', $cityId);
        }

        // Total count for stats/metadata
        $totalJobsCount = (clone $query)->count();

        $paginated = $query
            ->with([
                'jobPost' => function ($q): void {
                    $q->with([
                        'industry',
                        'state:id,name',
                        'city:id,name',
                        'creator:id,first_name,last_name,username,profile_image',
                    ])->withCount('applications');
                },
            ])
            ->orderByDesc('industry_job_post_saves.id')
            ->cursorPaginate($limit);

        $jobs = $paginated->getCollection()->map(fn ($save) => $save->jobPost)->filter()->values();
        $jobIds = $jobs->pluck('id')->all();

        $savedJobIds = ! empty($jobIds) ? array_fill_keys($jobIds, true) : [];

        $likedJobIds = ! empty($jobIds)
            ? IndustryJobPostLike::where('user_id', $currentUser->id)
                ->whereIn('industry_job_post_id', $jobIds)
                ->pluck('industry_job_post_id')
                ->flip()
                ->all()
            : [];

        $appliedJobs = ! empty($jobIds)
            ? IndustryJobApplication::where('applicant_id', $currentUser->id)
                ->whereIn('job_id', $jobIds)
                ->pluck('status', 'job_id')
                ->all()
            : [];

        $formattedData = $jobs->map(fn (IndustryJobPost $job) => (new IndustryJobPostResource($job, $likedJobIds, $savedJobIds, $appliedJobs, $currentUser))->resolve())->values();

        return response()->json([
            'success' => true,
            'message' => 'Saved jobs retrieved successfully.',
            'status' => 'success',
            'data' => $formattedData,
            'total' => $totalJobsCount,
            'pagination' => [
                'limit' => $paginated->perPage(),
                'per_page' => $paginated->perPage(),
                'next_cursor' => $paginated->nextCursor()?->encode(),
                'prev_cursor' => $paginated->previousCursor()?->encode(),
                'has_more_pages' => $paginated->hasMorePages(),
            ],
        ]);
    }

    /**
     * Validate that user has an active Pro Industry subscription and a company profile.
     */
    private function validateIndustryAccess(?User $user): ?JsonResponse
    {
        if (! $user instanceof User) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        if (! $user->hasActiveSubscription(PlanType::INDUSTRY)) {
            return response()->json([
                'success' => false,
                'message' => 'You must have an active Industry Pro subscription plan to create or publish a job post.',
            ], 403);
        }

        $industry = $user->industry;
        if (! $industry) {
            return response()->json([
                'success' => false,
                'message' => 'Your account is not associated with any company profile. Please create a company profile first.',
            ], 422);
        }

        return null;
    }

    /**
     * Validate job post payload.
     */
    private function validateJobPost(Request $request, bool $isDraft): array
    {
        $isRequired = $isDraft ? 'nullable' : 'required';

        return $request->validate([
            'status' => ['nullable', 'string', Rule::enum(IndustryJobPostStatus::class)],
            'job_title' => ['required', 'string', 'max:255'],
            'position' => [$isRequired, 'string', 'max:255'],
            'category' => [$isRequired, 'string', 'max:100'],
            'sub_category' => ['nullable', 'string', 'max:100'],
            'job_description' => [$isRequired, 'string'],

            'work_mode' => [$isRequired, 'string', 'in:remote,on_site,hybrid'],
            'employment_type' => [$isRequired, 'string', 'in:full_time,part_time,short_term,contract,internship'],

            'level' => ['nullable', 'string', 'max:100'],
            'experience' => ['nullable', 'string', 'max:100'],
            'network_type' => [$isRequired, 'string', 'in:psychology,neuroscience'],
            'employment_offering' => [
                $isRequired,
                'string',
                Rule::in([
                    'state_institutions',
                    'academic_institutions',
                    'private_practice',
                    'biotech_industry',
                    'psychotropics_industry',
                    'publications_industry',
                ]),
            ],

            'state_id' => [
                Rule::requiredIf(! $isDraft && $request->input('work_mode') !== 'remote'),
                'nullable',
                'integer',
                'exists:states,id',
            ],
            'city_id' => [
                Rule::requiredIf(! $isDraft && $request->input('work_mode') !== 'remote'),
                'nullable',
                'integer',
                Rule::exists('cities', 'id')->when($request->filled('state_id'), fn ($rule) => $rule->where('state_id', $request->input('state_id'))),
            ],

            'email' => [$isRequired, 'email', 'max:255'],
            'phone_number' => [$isRequired, 'string', 'max:50'],
            'website' => ['nullable', 'string', 'max:255', 'not_regex:/^(javascript|vbscript|data):/i'],

            'salary_type' => [$isRequired, 'string', 'in:Salary,Hourly,Volunteer,Other,Monthly,Yearly,Negotiable,salary,hourly,volunteer,other,monthly,yearly,negotiable'],
            'salary_min' => [
                $this->isOptionalSalaryRangeType((string) $request->input('salary_type')) ? 'nullable' : $isRequired,
                'numeric',
                'min:0',
            ],
            'salary_max' => [
                $this->isOptionalSalaryRangeType((string) $request->input('salary_type')) ? 'nullable' : $isRequired,
                'numeric',
                ($request->filled('salary_min') && ! $this->isNonMonetarySalaryType((string) $request->input('salary_type'))) ? 'gte:salary_min' : 'min:0',
            ],

            'location_url' => ['nullable', 'string', 'max:1000', 'not_regex:/^(javascript|vbscript|data):/i'],
            'tags' => ['nullable'],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'announcement_start_date' => ['nullable', 'date'],
            'announcement_end_date' => ['nullable', 'date', 'after_or_equal:announcement_start_date'],
            'information_confirmed' => [$isDraft ? 'nullable' : 'accepted'],
        ]);
    }

    /**
     * Format and sanitize tags payload.
     */
    private function formatTags(mixed $tags): ?array
    {
        if (is_string($tags)) {
            return array_values(array_filter(array_map(trim(...), explode(',', $tags))));
        }

        if (is_array($tags)) {
            return array_values(array_filter(array_map(fn ($item): ?string => is_scalar($item) ? trim((string) $item) : null, $tags)));
        }

        return null;
    }

    /**
     * Normalize known salary type strings to canonical Title Case.
     */
    private function normalizeSalaryType(?string $salaryType): ?string
    {
        if ($salaryType === null || trim($salaryType) === '') {
            return null;
        }

        return match (strtolower(trim($salaryType))) {
            'salary' => 'Salary',
            'hourly' => 'Hourly',
            'volunteer' => 'Volunteer',
            'other' => 'Other',
            'monthly' => 'Monthly',
            'yearly' => 'Yearly',
            'negotiable' => 'Negotiable',
            default => $salaryType,
        };
    }

    /**
     * Determine whether the given salary type has no numeric compensation range.
     */
    private function isNonMonetarySalaryType(?string $salaryType): bool
    {
        return in_array(strtolower(trim((string) $salaryType)), ['volunteer', 'negotiable'], true);
    }

    /**
     * Determine whether min/max numeric salary bounds are optional for the given pay type.
     */
    private function isOptionalSalaryRangeType(?string $salaryType): bool
    {
        return in_array(strtolower(trim((string) $salaryType)), ['volunteer', 'negotiable', 'other'], true);
    }

    /**
     * Generate unique job ID prefixed by industry ID.
     */
    private function generateUniqueJobId(int $industryId): string
    {
        return IndustryJobPost::generateUniqueJobId($industryId);
    }
}
