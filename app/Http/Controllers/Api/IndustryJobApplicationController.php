<?php

namespace App\Http\Controllers\Api;

use App\Enums\IndustryJobPostStatus;
use App\Enums\JobApplicationStatus;
use App\Enums\PlanType;
use App\Http\Controllers\Controller;
use App\Models\IndustryJobApplication;
use App\Models\IndustryJobPost;
use App\Notifications\JobApplicationStatusUpdatedNotification;
use App\Services\Job\JobApplicationService;
use App\Services\Social\VerifiedBadges;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

class IndustryJobApplicationController extends Controller
{
    public function __construct(
        protected JobApplicationService $jobApplicationService
    ) {}

    public function myApplications(Request $request): JsonResponse
    {
        $user = auth('api')->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized.',
            ], 401);
        }

        $statusInput = strtolower(trim((string) $request->query('status', 'all')));
        $statusAliases = [
            'interview' => JobApplicationStatus::INTERVIEWED->value,
            'offering' => JobApplicationStatus::OFFERED->value,
            'reject' => JobApplicationStatus::REJECTED->value,
            'accepted' => JobApplicationStatus::HIRED->value,
            'acceptance' => JobApplicationStatus::HIRED->value,
        ];
        $status = $statusAliases[$statusInput] ?? $statusInput;

        $limit = max(1, min($request->integer('limit', $request->integer('per_page', 10)), 100));

        // 1. Calculate status counts for all JobApplicationStatus cases
        $rawCounts = IndustryJobApplication::where('applicant_id', $user->id)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->toArray();

        $statusCounts = [
            'all' => (int) array_sum($rawCounts),
            JobApplicationStatus::PENDING->value => (int) ($rawCounts[JobApplicationStatus::PENDING->value] ?? 0),
            JobApplicationStatus::REVIEWING->value => (int) ($rawCounts[JobApplicationStatus::REVIEWING->value] ?? 0),
            JobApplicationStatus::SHORTLISTED->value => (int) ($rawCounts[JobApplicationStatus::SHORTLISTED->value] ?? 0),
            JobApplicationStatus::INTERVIEWED->value => (int) ($rawCounts[JobApplicationStatus::INTERVIEWED->value] ?? 0),
            JobApplicationStatus::OFFERED->value => (int) ($rawCounts[JobApplicationStatus::OFFERED->value] ?? 0),
            JobApplicationStatus::HIRED->value => (int) ($rawCounts[JobApplicationStatus::HIRED->value] ?? 0),
            JobApplicationStatus::REJECTED->value => (int) ($rawCounts[JobApplicationStatus::REJECTED->value] ?? 0),
        ];

        // 2. Query applications of the authenticated user
        $userIndustryId = $user->industry?->id;

        $query = IndustryJobApplication::query()
            ->where('applicant_id', $user->id)
            ->with([
                'job' => function ($q): void {
                    $q->select('id', 'job_id', 'slug', 'job_title', 'position', 'work_mode', 'employment_type', 'salary_min', 'salary_max', 'industry_id', 'state_id', 'city_id', 'created_by')
                        ->with(['industry:id,created_by,name,slug,logo,created_by', 'state:id,name', 'city:id,name']);
                },
                'attachments',
            ])
            ->latest('id');

        if ($status !== 'all' && $status !== '') {
            $query->where('status', $status);
        }

        $paginated = $query->cursorPaginate($limit);

        $formattedData = $paginated->getCollection()->map(function (IndustryJobApplication $application) use ($user, $userIndustryId): array {
            $job = $application->job;

            $isOwnIndustry = $job && (
                ((int) $job->created_by === (int) $user->id) ||
                ($job->industry && (int) $job->industry->created_by === (int) $user->id) ||
                ($userIndustryId && (int) $job->industry_id === (int) $userIndustryId)
            );

            return [
                'id' => $application->id,
                'application_id' => $application->application_id,
                'application_type' => $application->application_type,
                'full_name' => $application->full_name ?: trim(($user->first_name ?? '').' '.($user->last_name ?? '')),
                'email' => $application->email ?: $user->email,
                'phone_number' => $application->phone_number ?: ($user->phone_number ?? null),
                'experiences' => $application->experiences,
                'current_position' => $application->current_position,
                'expected_salary' => $application->expected_salary,
                'location' => $application->location,
                'linkedin_url' => $application->linkedin_url,
                'portfolio_url' => $application->portfolio_url,
                'cover_letter' => $application->cover_letter,
                'about_yourself' => $application->about_yourself,
                'skills' => $application->skills,
                'status' => $application->status,
                'resume_url' => $application->resume_url,
                'attachments' => $application->attachmentList(),
                'applied_at' => $application->created_at?->toDateTimeString(),
                'created_at' => $application->created_at?->toDateTimeString(),
                'job' => $job ? [
                    'id' => $job->id,
                    'job_id' => $job->job_id,
                    'slug' => $job->slug,
                    'job_title' => $job->job_title,
                    'position' => $job->position,
                    'work_mode' => $job->work_mode,
                    'employment_type' => $job->employment_type,
                    'salary_min' => $job->salary_min,
                    'salary_max' => $job->salary_max,
                    'industry' => $job->industry ? [
                        'id' => $job->industry->id,
                        'name' => $job->industry->name,
                        'slug' => $job->industry->slug,
                        'logo' => $job->industry->logo,
                        'has_verified_badge' => (bool) $job->industry?->has_verified_badge,
                        'is_own_industry' => $isOwnIndustry,
                    ] : null,
                    'state' => $job->state?->name,
                    'city' => $job->city?->name,
                ] : null,
            ];
        });

        $filteredTotal = ($status !== 'all' && $status !== '')
            ? ($statusCounts[$status] ?? 0)
            : $statusCounts['all'];

        return response()->json([
            'success' => true,
            'message' => $paginated->isEmpty() ? 'No job applications found.' : 'Applications retrieved successfully.',
            'status' => 'success',
            'status_counts' => $statusCounts,
            'current_status' => $status,
            'data' => $formattedData,
            'total' => $filteredTotal,
            'pagination' => [
                'limit' => $paginated->perPage(),
                'per_page' => $paginated->perPage(),
                'next_cursor' => $paginated->nextCursor()?->encode(),
                'prev_cursor' => $paginated->previousCursor()?->encode(),
                'has_more_pages' => $paginated->hasMorePages(),
            ],
        ], 200);
    }

    public function applyJob(Request $request, $jobId): JsonResponse
    {
        $user = auth('api')->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized.',
            ], 401);
        }

        // 1. Plan check: Premium and Industry Pro members can apply to jobs, Basic members cannot.
        if (! $user->hasActiveSubscription(PlanType::PREMIUM) && ! $user->hasActiveSubscription(PlanType::INDUSTRY)) {
            return response()->json([
                'success' => false,
                'message' => 'You need an active Premium or Industry Pro plan to apply for jobs.',
            ], 403);
        }

        // 2. Job Post Check
        $jobPost = IndustryJobPost::find($jobId);
        if (! $jobPost) {
            return response()->json([
                'success' => false,
                'message' => 'Job post not found.',
            ], 404);
        }

        // JIT auto-sync: Check if deadline has passed
        if ($jobPost->announcement_end_date && $jobPost->announcement_end_date->copy()->endOfDay()->isPast()) {
            if ($jobPost->status === IndustryJobPostStatus::PUBLISHED) {
                $jobPost->update(['status' => IndustryJobPostStatus::EXPIRED]);
            }

            return response()->json([
                'success' => false,
                'message' => 'The application deadline for this job has expired.',
            ], 422);
        }

        // Must be published to accept applications
        $statusValue = $jobPost->status instanceof \BackedEnum ? $jobPost->status->value : (string) $jobPost->status;
        $isScheduled = $jobPost->announcement_start_date && Carbon::parse($jobPost->announcement_start_date)->startOfDay()->isFuture();

        if ($statusValue !== IndustryJobPostStatus::PUBLISHED->value || $isScheduled) {
            $message = match ($statusValue) {
                IndustryJobPostStatus::ARCHIVE->value => 'This job post has been archived by the employer and is no longer accepting applications.',
                IndustryJobPostStatus::EXPIRED->value => 'The application deadline for this job post has expired.',
                IndustryJobPostStatus::PAUSED->value => 'This job post is currently paused and not accepting new applications.',
                IndustryJobPostStatus::CLOSED->value => 'This job post has been closed by the employer.',
                default => $isScheduled ? 'This job post is scheduled and has not opened for applications yet.' : 'This job post is not currently accepting applications.',
            };

            return response()->json([
                'success' => false,
                'message' => $message,
            ], 422);
        }

        // An Industry Pro member may apply to a job of their own company too (client decision, 2026-12-28).

        // Already applied check
        $alreadyApplied = IndustryJobApplication::where('job_id', $jobPost->id)
            ->where('applicant_id', $user->id)
            ->exists();

        if ($alreadyApplied) {
            return response()->json([
                'success' => false,
                'message' => 'You have already applied for this job position.',
            ], 422);
        }

        $request->input('application_type');

        // 3. Validation
        $validated = $request->validate([
            'application_type' => ['nullable', 'in:custom,quick'],
            'full_name' => ['required_unless:application_type,quick', 'nullable', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'phone_number' => ['nullable', 'string', 'max:30'],
            'experiences' => ['nullable', 'string', 'max:255'],
            'current_position' => ['nullable', 'string', 'max:255'],
            'expected_salary' => ['nullable', 'numeric', 'min:0'],
            'location' => ['nullable', 'string', 'max:255'],
            'linkedin_url' => ['nullable', 'url', 'max:255'],
            'portfolio_url' => ['nullable', 'url', 'max:255'],
            'cover_letter' => ['nullable', 'string', 'max:5000'],
            'about_yourself' => ['nullable', 'string', 'max:5000'],
            'skills' => ['nullable'], // String ba Array duto-e support korbe
            // One file as `resume` (older apps) or several as `resumes[]` (a resume, a CV and more).
            'resume' => ['required_without:resumes', 'nullable', 'file', 'mimes:pdf,doc,docx,jpg,png', 'max:10240'], // 10MB each
            'resumes' => ['required_without:resume', 'nullable', 'array', 'max:'.JobApplicationService::MAX_FILES],
            'resumes.*' => ['file', 'mimes:pdf,doc,docx,jpg,png', 'max:10240'],
        ], [
            'resume.required_without' => 'Please upload your resume.',
            'resumes.required_without' => 'Please upload your resume.',
            'resumes.max' => 'You can attach up to '.JobApplicationService::MAX_FILES.' files.',
        ]);

        $files = array_values(array_filter(
            [$request->file('resume'), ...((array) $request->file('resumes', []))],
            fn ($file): bool => $file instanceof UploadedFile,
        ));

        if (count($files) > JobApplicationService::MAX_FILES) {
            return response()->json([
                'success' => false,
                'message' => 'You can attach up to '.JobApplicationService::MAX_FILES.' files.',
                'errors' => ['resumes' => ['You can attach up to '.JobApplicationService::MAX_FILES.' files.']],
            ], 422);
        }

        $application = $this->jobApplicationService->apply($user, $jobPost, $validated, $files);

        return response()->json([
            'success' => true,
            'message' => 'Your job application has been submitted successfully.',
            'data' => [
                'id' => $application->id,
                'application_id' => $application->application_id,
                'job_id' => $application->job_id,
                'applicant_id' => $application->applicant_id,
                'application_type' => $application->application_type,
                'expected_salary' => $application->expected_salary,
                'resume_url' => $application->resume_url,
                'attachments' => $application->attachmentList(),
                'created_at' => $application->created_at->toDateTimeString(),
            ],
        ], 201);
    }

    /**
     * Nirdisto job-er shob applicant-der list dekha.
     * Access: System Admin, Original Job Creator, ebong Industry-r bortoman Owner.
     */
    public function jobApplicants(Request $request, $jobId): JsonResponse
    {
        $user = auth('api')->user();

        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $jobPost = IndustryJobPost::with([
            'industry:id,created_by,name,logo,created_by',
            'state:id,name',
            'city:id,name',
        ])
            ->withCount('applications')
            ->find($jobId);

        if (! $jobPost) {
            return response()->json(['success' => false, 'message' => 'Job post not found.'], 404);
        }

        $isAdmin = method_exists($user, 'hasRole') && ($user->hasRole('admin') || $user->hasRole('super-admin'));
        $isJobCreator = $jobPost->created_by && ((int) $jobPost->created_by === (int) $user->id);
        $isIndustryOwner = $jobPost->industry && ((int) $jobPost->industry->created_by === (int) $user->id);

        if (! $isAdmin && ! $isJobCreator && ! $isIndustryOwner) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to view applicants for this job post.',
            ], 403);
        }

        $rawCounts = IndustryJobApplication::where('job_id', $jobPost->id)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->toArray();

        $statusCounts = [
            'all' => (int) $jobPost->applications_count,
            'pending' => (int) ($rawCounts['pending'] ?? 0),
            'reviewing' => (int) ($rawCounts['reviewing'] ?? 0),
            'shortlisted' => (int) ($rawCounts['shortlisted'] ?? 0),
            'interviewed' => (int) ($rawCounts['interviewed'] ?? 0),
            'offered' => (int) ($rawCounts['offered'] ?? 0),
            'hired' => (int) ($rawCounts['hired'] ?? 0),
            'rejected' => (int) ($rawCounts['rejected'] ?? 0),
        ];

        $status = strtolower(trim((string) $request->query('status', 'all')));
        $search = trim((string) $request->query('search', ''));
        $page = max($request->integer('current_page', 1), 1);
        $limit = min(max($request->integer('limit', 10), 1), 100);

        // oldest('id') deya holo jate shobar ager application shobar age ashe
        $query = IndustryJobApplication::where('job_id', $jobPost->id)
            ->with(['applicant:id,first_name,last_name,username,email,profile_image'])
            ->oldest('id');

        if ($status !== 'all' && $status !== '') {
            $query->where('status', $status);
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search): void {
                $q->where('full_name', 'LIKE', "%{$search}%")
                    ->orWhere('email', 'LIKE', "%{$search}%")
                    ->orWhere('application_id', 'LIKE', "%{$search}%");
            });
        }

        $paginated = $query->paginate($limit, ['*'], 'page', $page);
        app(VerifiedBadges::class)->prime($paginated->getCollection()->pluck('applicant_id'));

        $formattedApplicants = $paginated->getCollection()->map(function (IndustryJobApplication $app) use ($jobPost): array {
            $avatar = null;
            if ($app->applicant) {
                $rawImg = $app->applicant->profile_image_url ?? $app->applicant->profile_image;
                if ($rawImg) {
                    $avatar = str_starts_with($rawImg, 'http') ? $rawImg : asset('storage/'.ltrim($rawImg, '/'));
                }
            }

            return [
                'id' => $app->id,
                'job_id' => '#'.($jobPost->job_id ?? $jobPost->id),
                'application_id' => $app->application_id,
                'applicant_name' => $app->full_name ?: trim(($app->applicant->first_name ?? '').' '.($app->applicant->last_name ?? '')),
                'applicant_id' => $app->applicant?->id,
                'applicant_username' => $app->applicant?->username,
                'has_verified_badge' => $app->applicant?->hasVerifiedBadge() ?? false,
                'email' => $app->email ?: $app->applicant?->email,
                'avatar' => $avatar,
                'position' => $app->current_position ?: ($app->experiences ?? 'N/A'),
                'applied_on' => $app->created_at ? $app->created_at->format('M d, Y') : 'N/A',
                'network' => $jobPost->network_type ? ucfirst($jobPost->network_type) : 'N/A',
                'status' => $app->status instanceof \BackedEnum ? $app->status->value : $app->status,
            ];
        });

        $industryLogo = null;
        if ($jobPost->industry) {
            $rawLogo = $jobPost->industry->logo ?? null;
            if ($rawLogo) {
                $industryLogo = str_starts_with($rawLogo, 'http') ? $rawLogo : asset('storage/'.ltrim($rawLogo, '/'));
            }
        }

        $locationParts = array_filter([$jobPost->city?->name, $jobPost->state?->name]);
        $locationStr = $locationParts !== [] ? implode(', ', $locationParts) : 'Remote';

        $jobSummary = [
            'id' => $jobPost->id,
            'job_id' => $jobPost->job_id,
            'slug' => $jobPost->slug,
            'title_header' => "{$jobPost->job_title}- ".($jobPost->industry->name ?? 'Company')."- Job ID:{$jobPost->job_id}",
            'website' => $jobPost->website ?? ($jobPost->industry->website ?? null),
            'meta_subtitle' => "{$locationStr} (".ucfirst($jobPost->work_mode ?? 'On-site').') • '.($jobPost->created_at ? $jobPost->created_at->diffForHumans() : '')." • {$jobPost->applications_count}+ Applicants",
            'industry_name' => $jobPost->industry->name ?? null,
            'industry_logo' => $industryLogo,
            'industry_has_verified_badge' => (bool) $jobPost->industry?->has_verified_badge,
            'badges' => array_values(array_filter([
                $jobPost->work_mode ? ucfirst($jobPost->work_mode) : null,
                $jobPost->employment_type ? ucwords(str_replace(['-', '_'], ' ', $jobPost->employment_type)) : null,
            ])),
        ];

        return response()->json([
            'success' => true,
            'message' => 'Job applicants retrieved successfully.',
            'job' => $jobSummary,
            'status_counts' => $statusCounts,
            'current_status' => $status,
            'data' => $formattedApplicants,
            'total' => $paginated->total(),
            'current_page' => $paginated->currentPage(),
            'last_page' => $paginated->lastPage(),
            'limit' => $paginated->perPage(),
        ], 200);
    }

    public function showApplication(Request $request, $id): JsonResponse
    {
        $user = auth('api')->user();

        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $application = IndustryJobApplication::with([
            'job.industry',
            'applicant:id,first_name,last_name,username,email,profile_image',
        ])->where(function ($q) use ($id): void {
            $q->where('id', $id)
                ->orWhere('application_id', (string) $id);
        })->first();

        if (! $application) {
            return response()->json(['success' => false, 'message' => 'Job application not found.'], 404);
        }

        $job = $application->job;
        $industry = $job?->industry;

        $isAdmin = method_exists($user, 'hasRole') && ($user->hasRole('admin') || $user->hasRole('super-admin'));
        $isApplicant = (int) $application->applicant_id === (int) $user->id;
        $isJobCreator = $job && $job->created_by && ((int) $job->created_by === (int) $user->id);
        $isIndustryOwner = $industry && ((int) $industry->created_by === (int) $user->id);

        if (! $isAdmin && ! $isApplicant && ! $isJobCreator && ! $isIndustryOwner) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to view this application.',
            ], 403);
        }

        // ----------------------------------------------------
        // 1. Dynamic Filter Navigation Logic (Status Auto Update-এর আগেই রান হবে)
        // ----------------------------------------------------
        $filterStatus = strtolower(trim((string) $request->query('status', 'all')));

        // Helper: Filter Query
        $getSiblingQuery = function () use ($application, $filterStatus) {
            $query = IndustryJobApplication::where('job_id', $application->job_id);

            if ($filterStatus !== 'all' && $filterStatus !== '') {
                $query->where('status', $filterStatus);
            }

            return $query;
        };

        // Ascending Order Logic (Oldest First)
        $prevId = $getSiblingQuery()
            ->where('id', '<', $application->id)
            ->orderBy('id', 'desc')
            ->value('id');

        $nextId = $getSiblingQuery()
            ->where('id', '>', $application->id)
            ->orderBy('id', 'asc')
            ->value('id');

        // Total Count & Position Count
        $totalCount = $getSiblingQuery()->count();
        $isCurrentInFilter = $getSiblingQuery()->where('id', $application->id)->exists();

        if ($isCurrentInFilter) {
            $olderCount = $getSiblingQuery()->where('id', '<', $application->id)->count();
            $currentPos = $olderCount + 1;
            $positionText = "Applicants {$currentPos} of {$totalCount}";
        } else {
            $currentPos = null;
            $positionText = "Applicants - of {$totalCount}";
        }

        // ----------------------------------------------------
        // 2. Auto Status Update: Pending -> Reviewing
        // ----------------------------------------------------
        $appStatus = $application->status instanceof \BackedEnum
            ? $application->status->value
            : $application->status;

        // Same rule for every application, a company owner's own included (client decision, 2026-12-28).
        $isCompanyViewer = $isJobCreator || $isIndustryOwner;

        if ($isCompanyViewer && $appStatus === JobApplicationStatus::PENDING->value) {
            $appStatus = JobApplicationStatus::REVIEWING->value;

            $application->update([
                'status' => $appStatus,
            ]);

            if ($application->applicant && $job) {
                $application->applicant->notify(
                    new JobApplicationStatusUpdatedNotification($application, $job, $appStatus, $user)
                );
            }
        }

        // ----------------------------------------------------
        // 3. Response Data Formatting
        // ----------------------------------------------------
        $applicantAvatar = null;
        if ($application->applicant) {
            $rawImg = $application->applicant->profile_image_url ?? $application->applicant->profile_image;
            if ($rawImg) {
                $applicantAvatar = str_starts_with($rawImg, 'http') ? $rawImg : asset('storage/'.ltrim($rawImg, '/'));
            }
        }

        $data = [
            'id' => $application->id,
            'application_id' => $application->application_id,
            'application_type' => $application->application_type,
            'full_name' => $application->full_name ?: trim(($application->applicant->first_name ?? '').' '.($application->applicant->last_name ?? '')),
            'email' => $application->email ?: $application->applicant?->email,
            'phone_number' => $application->phone_number,
            'experiences' => $application->experiences,
            'current_position' => $application->current_position,
            'expected_salary' => $application->expected_salary,
            'location' => $application->location,
            'linkedin_url' => $application->linkedin_url,
            'portfolio_url' => $application->portfolio_url,
            'cover_letter' => $application->cover_letter,
            'about_yourself' => $application->about_yourself,
            'skills' => $application->skills ?? [],
            'resume_url' => $application->resume_url,
            'attachments' => $application->attachmentList(),
            'status' => $appStatus,
            'applied_at' => $application->created_at?->format('M d, Y'),
            'updated_at' => $application->updated_at?->toDateTimeString(),

            // Dynamic Navigation details
            'navigation' => [
                'active_tab' => $filterStatus,
                'current_pos' => $currentPos,
                'total_count' => $totalCount,
                'prev_id' => $prevId,
                'next_id' => $nextId,
                'position_label' => $positionText,
                'has_previous' => ! is_null($prevId),
                'has_next' => ! is_null($nextId),
            ],

            'applicant' => $application->applicant ? [
                'id' => $application->applicant->id,
                'name' => trim(($application->applicant->first_name ?? '').' '.($application->applicant->last_name ?? '')),
                'username' => $application->applicant->username,
                'email' => $application->applicant->email,
                'profile_image' => $applicantAvatar,
                'has_verified_badge' => $application->applicant->hasVerifiedBadge(),
            ] : null,

            'job' => $job ? [
                'id' => $job->id,
                'job_id' => $job->job_id,
                'job_title' => $job->job_title,
                'position' => $job->position,
                'work_mode' => $job->work_mode,
                'industry' => $industry ? [
                    'id' => $industry->id,
                    'name' => $industry->name ?? null,
                    'slug' => $industry->slug ?? null,
                ] : null,
            ] : null,
        ];

        return response()->json([
            'success' => true,
            'message' => 'Job application retrieved successfully.',
            'data' => $data,
        ], 200);
    }

    /**
     * Nirdisto application-er status update kora.
     * Access: System Admin, Original Job Creator, ebong Industry-r bortoman Owner.
     */
    public function updateApplicationStatus(Request $request, $applicationId): JsonResponse
    {
        $user = auth('api')->user();

        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        // Application er shathe job.industry ebong applicant relation load kora
        $application = IndustryJobApplication::with(['job.industry', 'applicant'])
            ->where(function ($q) use ($applicationId): void {
                $q->where('id', $applicationId)
                    ->orWhere('application_id', (string) $applicationId);
            })->first();

        if (! $application) {
            return response()->json(['success' => false, 'message' => 'Application not found.'], 404);
        }

        if (! $this->jobApplicationService->canManageApplication($user, $application)) {
            return response()->json([
                'success' => false,
                'message' => 'You are not authorized to update this application status.',
            ], 403);
        }

        $validated = $request->validate([
            'status' => ['required', Rule::enum(JobApplicationStatus::class)],
        ]);

        $newStatus = $validated['status'] instanceof \BackedEnum
            ? $validated['status']->value
            : $validated['status'];

        $application = $this->jobApplicationService->updateStatus($user, $application, $newStatus);

        return response()->json([
            'success' => true,
            'message' => "Application status updated to {$newStatus} successfully.",
            'data' => [
                'id' => $application->id,
                'application_id' => $application->application_id,
                'status' => $application->status instanceof \BackedEnum ? $application->status->value : $application->status,
                'updated_at' => $application->updated_at->toDateTimeString(),
            ],
        ]);
    }
}
