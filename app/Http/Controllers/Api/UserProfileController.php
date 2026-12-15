<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Connection;
use App\Models\Education;
use App\Models\Experience;
use App\Models\Industry;
use App\Models\Institution;
use App\Models\LoginActivity;
use App\Models\Skill;
use App\Models\User;
use App\Services\Auth\RefreshTokenService;
use App\Services\Media\ProfileImageService;
use App\Services\Profile\ProfileSetupChecklistService;
use App\Services\Security\SecurityAuditService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class UserProfileController extends Controller
{
    public function show(Request $request)
    {
        $user = $request->user()->load([
            'profile.currentPosition',
            'profile.currentInstitute',
            'educations.institution',
            'experiences.company',
        ]);

        $isOwnProfile = true;

        $totalConnections = Connection::query()
            ->accepted()
            ->forUser($user->id)
            ->whereHas('sender', fn ($q) => $q->whereNull('deleted_at'))
            ->whereHas('receiver', fn ($q) => $q->whereNull('deleted_at'))
            ->count();

        $skills = Skill::query()
            ->select(['id', 'name'])
            ->whereIn('id', $user->profile?->skills_id ?? [])
            ->orderBy('name')
            ->get();

        // profile objects
        $currentPositionCompany = $user->profile?->currentPosition; // Company
        $currentInstitute = $user->profile?->currentInstitute;

        return response()->json([
            'status' => 'success',
            'data' => [
                'id' => $user->id,
                'username' => $user->username,
                'is_own_profile' => $isOwnProfile,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'title' => $user->title,
                'about' => $user->profile?->about,
                'country' => $user->profile?->country,
                'postal_code' => $user->profile?->postal_code,
                'profession' => $user->profile?->profession ?? [],
                'interests' => $user->profile?->interests ?? [],
                'followed_industries' => $this->formatFollowedIndustries($user, $user),
                'suggested_industries' => $this->formatSuggestedIndustries($user),
                'notify_jobs' => (bool) ($user->profile?->notify_jobs ?? true),
                'notify_publications' => (bool) ($user->profile?->notify_publications ?? true),
                'notify_residency' => (bool) ($user->profile?->notify_residency ?? true),
                'notify_offers' => (bool) ($user->profile?->notify_offers ?? true),
                'setup_checklist' => $this->resolveSetupChecklist($user),
                'groups_count' => $user->groups()->count(),
                'total_connections' => $totalConnections,

                'current_position_id' => $user->profile?->current_position_id,
                'current_institute_id' => $user->profile?->current_institute_id,

                'current_position' => $currentPositionCompany ? [
                    'id' => $currentPositionCompany->id,
                    'name' => $currentPositionCompany->name,
                ] : null,

                'current_institute' => $currentInstitute ? [
                    'id' => $currentInstitute->id,
                    'name' => $currentInstitute->name,
                ] : null,

                'profile_image_url' => $user->profile_image_url,
                'has_verified_badge' => (bool) $user?->has_verified_badge,
                'cover_image_url' => $user->cover_image_url,

                'skills' => $skills,

                'experiences' => $user->experiences->map(fn ($experience): array => [
                    'id' => $experience->id,
                    'company_id' => $experience->company_id,
                    'company' => [
                        'id' => $experience->company?->id,
                        'name' => $experience->company?->name,
                    ],
                    'title' => $experience->title,
                    'start_date' => $experience->start_date,
                    'end_date' => $experience->end_date,
                    'is_current' => $experience->is_current,
                    'status' => $experience->formatted_end_date_attribute,
                    'description' => $experience->description,
                    'skills' => $experience->skills_data,
                ])->values(),

                'educations' => $user->educations->map(fn ($education): array => [
                    'id' => $education->id,
                    'institution_id' => $education->institution_id,
                    'institution' => [
                        'id' => $education->institution?->id,
                        'name' => $education->institution?->name,
                    ],
                    'degree' => $education->degree,
                    'field_study' => $education->field_study,
                    'start_month' => $education->start_month,
                    'start_year' => $education->start_year,
                    'end_month' => $education->end_month,
                    'end_year' => $education->end_year,
                    'grade' => $education->grade,
                    'description' => $education->description,
                    'activities' => $education->activities,
                    'is_current' => $education->is_current,
                    'status' => $education->status,
                    'skills' => $education->skills_data,
                ])->values(),
            ],
        ], 200);
    }

    public function showUserProfile(Request $request, $username)
    {
        $currentUser = $request->user();

        $user = User::with([
            'profile.currentPosition',
            'profile.currentInstitute',
            'educations.institution',
            'experiences.company',
        ])
            ->byIdentifier($username)
            ->whereNull('deleted_at')
            ->first();

        if (! $user || $user->isShieldedFrom($currentUser)) {
            return response()->json([
                'status' => 'error',
                'message' => 'User profile not found',
            ], 404);
        }

        $isOwnProfile = $currentUser->id === $user->id;

        $state = 'not_connected';
        $actionLabel = 'Connect';
        $pendingRequestId = null;
        $isFollowing = false;

        if ($isOwnProfile) {
            $state = 'self';
            $actionLabel = 'Edit Profile';
        } else {
            $connection = Connection::query()
                ->where(function ($query) use ($currentUser, $user): void {
                    $query->where('sender_id', $currentUser->id)
                        ->where('receiver_id', $user->id);
                })
                ->orWhere(function ($query) use ($currentUser, $user): void {
                    $query->where('sender_id', $user->id)
                        ->where('receiver_id', $currentUser->id);
                })
                ->first();

            if ($connection) {
                if ($connection->status === Connection::STATUS_ACCEPTED) {
                    $state = 'accepted';
                    $actionLabel = 'Connected';
                } elseif ($connection->status === Connection::STATUS_PENDING) {
                    if ($connection->sender_id === $currentUser->id) {
                        $state = 'pending_sent';
                        $actionLabel = 'Pending';
                        $pendingRequestId = $connection->id;
                    } else {
                        $state = 'pending_received';
                        $actionLabel = 'Accept';
                        $pendingRequestId = $connection->id;
                    }
                }
            }
            $isFollowing = $currentUser->following()->where('following_id', $user->id)->exists();
        }

        $privacySetting = $user->profile->privacy_profile_activity ?? 'everyone';
        $isPrivateProfile = false;

        if (! $isOwnProfile) {
            if ($privacySetting === 'nobody') {
                $isPrivateProfile = true;
            } elseif ($privacySetting === 'only_connected' && $state !== 'accepted') {
                $isPrivateProfile = true;
            }
        }

        $canSeeDetails = ! $isPrivateProfile;

        $totalConnections = Connection::query()
            ->accepted()
            ->forUser($user->id)
            ->whereHas('sender', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->whereHas('receiver', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->count();

        $mutualConnections = ! $isOwnProfile
            ? $this->resolveMutualConnectionsSummary($currentUser->id, $user->id)
            : ['count' => 0, 'preview' => []];

        $skills = ($canSeeDetails) ? Skill::query()
            ->select(['id', 'name'])
            ->whereIn('id', $user->profile?->skills_id ?? [])
            ->orderBy('name')
            ->get() : collect([]);

        $currentPosition = $user->profile?->currentPosition;
        $currentInstitute = $user->profile?->currentInstitute;

        return response()->json([
            'status' => 'success',
            'data' => [
                'is_own_profile' => $isOwnProfile,
                'is_private_profile' => $isPrivateProfile,
                'connection_status' => [
                    'state' => $state,
                    'action_label' => $actionLabel,
                    'pending_request_id' => $pendingRequestId,
                    'is_connected' => $state === 'accepted',
                    'is_following' => $isFollowing,
                ],

                'id' => $user->id,
                'username' => $user->username,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'title' => $user->title,
                'about' => $canSeeDetails ? $user->profile?->about : null,
                'profile_image_url' => $user->profile_image_url,
                'has_verified_badge' => (bool) $user?->has_verified_badge,
                'cover_image_url' => $user->cover_image_url,
                'country' => $canSeeDetails ? $user->profile?->country : null,
                'profession' => $canSeeDetails ? ($user->profile?->profession ?? []) : [],
                'interests' => $canSeeDetails ? ($user->profile?->interests ?? []) : [],
                'followed_industries' => $canSeeDetails
                    ? $this->formatFollowedIndustries($user, $currentUser)
                    : [],
                'total_connections' => $totalConnections,
                'mutual_connections' => $mutualConnections,

                'current_position' => $currentPosition ? [
                    'id' => $currentPosition->id,
                    'company_name' => $currentPosition->name,
                ] : null,
                'current_institute' => $currentInstitute ? [
                    'id' => $currentInstitute->id,
                    'name' => $currentInstitute->name,
                ] : null,

                'skills' => $skills,
                'experiences' => $canSeeDetails ? $user->experiences->map(fn ($experience): array => [
                    'id' => $experience->id,
                    'company_id' => $experience->company_id,
                    'company' => [
                        'id' => $experience->company?->id,
                        'name' => $experience->company?->name,
                    ],
                    'title' => $experience->title,
                    'start_date' => $experience->start_date,
                    'end_date' => $experience->end_date,
                    'is_current' => $experience->is_current,
                    'status' => $experience->formatted_end_date_attribute,
                    'description' => $experience->description,
                    'skills' => $experience->skills_data,
                ])->values() : [],
                'educations' => $canSeeDetails ? $user->educations->map(fn ($education): array => [
                    'id' => $education->id,
                    'institution_id' => $education->institution_id,
                    'institution' => [
                        'id' => $education->institution?->id,
                        'name' => $education->institution?->name,
                    ],
                    'degree' => $education->degree,
                    'field_study' => $education->field_study,
                    'start_month' => $education->start_month,
                    'start_year' => $education->start_year,
                    'end_month' => $education->end_month,
                    'end_year' => $education->end_year,
                    'grade' => $education->grade,
                    'description' => $education->description,
                    'activities' => $education->activities,
                    'is_current' => $education->is_current,
                    'status' => $education->status,
                    'skills' => $education->skills_data,
                ])->values() : [],
            ],
        ], 200);
    }

    public function setupProfile(Request $request, ProfileImageService $profileImageService)
    {
        if ($request->has('group_ids') && is_string($request->group_ids)) {
            $request->merge([
                'group_ids' => explode(',', $request->group_ids),
            ]);
        }

        $booleanMerge = [];
        foreach (['notify_jobs', 'notify_publications', 'notify_residency', 'notify_offers', 'is_current'] as $boolField) {
            if ($request->has($boolField) && ! is_null($request->input($boolField))) {
                $booleanMerge[$boolField] = filter_var($request->input($boolField), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            }
        }
        if ($booleanMerge !== []) {
            $request->merge($booleanMerge);
        }

        $validated = $request->validate([
            'first_name' => 'required|string',
            'last_name' => 'required|string',
            'profile_image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:5120',
            'title' => 'required|string|max:120',
            'country' => 'required',
            'profession' => 'required|string',
            'interests' => 'nullable|string',
            'study_category' => 'nullable|string',
            'field_study' => 'nullable|string',
            'postal_code' => 'nullable|string',
            'highest_degree' => 'nullable|string',
            'institution' => 'nullable|string',
            'graduation_year' => 'nullable|string',
            'about' => 'nullable|string|max:250',
            'skills' => 'nullable|array',
            'skills.*' => 'string',
            'current_position_id' => 'nullable|integer|exists:experiences,id',
            'current_institute_id' => 'nullable|integer|exists:institutions,id',

            // Education
            'start_month' => 'required_with:institution|nullable|string|in:January,February,March,April,May,June,July,August,September,October,November,December',

            'start_year' => [
                'required_with:institution',
                'nullable',
                'integer',
                'min:1900',
                function ($attribute, $value, $fail) use ($request): void {
                    $month = $request->input('start_month');
                    if ($value && $month) {
                        $startDate = Carbon::parse("1 {$month} {$value}");
                        if ($startDate->isFuture()) {
                            $fail('Start date cannot be greater than the current month and year.');
                        }
                    }
                },
            ],

            'is_current' => 'required_with:institution|nullable|boolean',
            'end_month' => [
                Rule::requiredIf(fn () => $request->filled('institution') && $request->input('is_current') === false),
                'nullable',
                'string',
                'in:January,February,March,April,May,June,July,August,September,October,November,December',
            ],
            'end_year' => [
                Rule::requiredIf(fn () => $request->filled('institution') && $request->input('is_current') === false),
                'nullable',
                'integer',
                'min:1900',
                function ($attribute, $value, $fail) use ($request): void {
                    $startYear = $request->input('start_year');
                    $startMonth = $request->input('start_month');
                    $endMonth = $request->input('end_month');

                    if ($value && $endMonth && $startYear && $startMonth) {
                        $startDate = Carbon::parse("1 {$startMonth} {$startYear}");
                        $endDate = Carbon::parse("1 {$endMonth} {$value}");
                        if ($endDate->isBefore($startDate)) {
                            $fail('End date cannot be before the start date.');
                        }
                    }
                },
            ],
            // 'start_month' => 'required_with:institution|nullable|string|in:January,February,March,April,May,June,July,August,September,October,November,December',
            // 'start_year' => 'required_with:institution|nullable|integer|min:1900|max:' . (date('Y') + 10),
            // 'is_current' => 'required_with:institution|nullable|boolean',
            // 'end_month' => 'required_if:is_current,false,0|nullable|string|in:January,February,March,April,May,June,July,August,September,October,November,December',
            // 'end_year' => 'required_if:is_current,false,0|nullable|integer|min:1900|max:' . (date('Y') + 10),

            'notify_jobs' => 'nullable|boolean',
            'notify_publications' => 'nullable|boolean',
            'notify_residency' => 'nullable|boolean',
            'notify_offers' => 'nullable|boolean',
            'group_ids' => 'nullable|array',
            'group_ids.*' => 'exists:groups,id',
        ]);

        $user = $request->user();

        if (! $user->username) {
            $baseSlug = Str::slug($request->first_name.' '.$request->last_name, '-');
            if ($baseSlug === '') {
                $baseSlug = 'user';
            }
            $finalUsername = $baseSlug;
            $counter = 1;

            while (User::where('username', $finalUsername)->exists()) {
                $finalUsername = $baseSlug.'-'.$counter;
                $counter++;
            }
            $user->username = $finalUsername;
        }

        $professionArray = $request->filled('profession')
            ? array_values(array_filter(array_map(trim(...), explode(',', (string) $request->profession))))
            : [];
        $interestsArray = $request->filled('interests')
            ? array_values(array_filter(array_map(trim(...), explode(',', (string) $request->interests))))
            : [];
        $skillIds = [];

        if ($request->has('skills')) {
            foreach ($request->skills as $skillName) {
                $skill = Skill::findOrCreateFromUserInput((string) $skillName);
                $skillIds[] = $skill->id;
            }
        }

        $currentPositionId = $this->resolveCurrentPositionId($request, $validated['current_position_id'] ?? null);
        $currentInstituteId = $this->resolveCurrentInstituteId($request, $validated['current_institute_id'] ?? null);

        $imagePath = $user->profile_image;
        if ($request->hasFile('profile_image')) {
            $imagePath = $profileImageService->storeUploaded(
                $request->file('profile_image'),
                $user->profile_image,
            );
        }

        $user->update([
            'first_name' => $request->first_name,
            'last_name' => $request->last_name,
            'title' => $request->filled('title') ? trim((string) $request->title) : $user->title,
            'profile_image' => $imagePath,
            'username' => $user->username,
        ]);

        $existingProfile = $user->profile;
        $institutionName = trim((string) ($validated['institution'] ?? ''));
        $degree = trim((string) ($validated['highest_degree'] ?? ''));
        $hasOnboardingEducation = $institutionName !== '' && $degree !== '';

        $user->profile()->updateOrCreate(
            ['user_id' => $user->id],
            [
                'country' => $request->country,
                'postal_code' => $request->postal_code,
                'profession' => $professionArray,
                'highest_degree' => $request->highest_degree,
                'study_category' => $request->study_category,
                'field_study' => $request->field_study,
                'institution' => $request->institution,
                'graduation_year' => $request->graduation_year,
                'interests' => $interestsArray,
                'skills_id' => $skillIds,
                'current_position_id' => $currentPositionId,
                'current_institute_id' => $currentInstituteId,
                'about' => $request->about,

                'notify_jobs' => is_null($request->input('notify_jobs')) ? true : $request->boolean('notify_jobs'),
                'notify_publications' => is_null($request->input('notify_publications')) ? true : $request->boolean('notify_publications'),
                'notify_residency' => is_null($request->input('notify_residency')) ? true : $request->boolean('notify_residency'),
                'notify_offers' => is_null($request->input('notify_offers')) ? true : $request->boolean('notify_offers'),
                'setup_education_completed' => $hasOnboardingEducation
                    ? true
                    : (bool) ($existingProfile?->setup_education_completed ?? false),
                'setup_alerts_completed' => $hasOnboardingEducation
                    ? true
                    : (bool) ($existingProfile?->setup_alerts_completed ?? false),
            ]
        );

        if ($request->has('group_ids')) {
            $user->groups()->syncWithoutDetaching($request->group_ids);
        }

        if ($hasOnboardingEducation) {
            $institution = Institution::findOrCreateFromUserInput($institutionName);

            $isCurrent = $request->boolean('is_current');

            Education::query()->updateOrCreate(
                [
                    'user_id' => $user->id,
                    'institution_id' => $institution->id,
                    'degree' => $degree,
                ],
                [
                    'field_study' => $validated['field_study'] ?? null,
                    'start_month' => $validated['start_month'],
                    'start_year' => $validated['start_year'],
                    'end_month' => $isCurrent ? null : $validated['end_month'],
                    'end_year' => $isCurrent ? null : $validated['end_year'],
                    'is_current' => $isCurrent,
                    'skills_id' => $skillIds,
                ]
            );
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Profile completed successfully!',
            'data' => $user->load('profile', 'groups:id,name,logo'),
        ], 200);
    }

    public function update(Request $request, ProfileImageService $profileImageService)
    {
        $allowedFields = [
            'first_name',
            'last_name',
            'title',
            'mobile',
            'country',
            'address',
            'state_id',
            'postal_code',
            'skills',
            'profession',
            'interests',
            'notify_jobs',
            'notify_publications',
            'notify_residency',
            'notify_offers',
            'current_position_id',
            'current_institute_id',
            'about',
        ];

        $requestedFields = array_keys($request->all());

        $extraFields = array_diff($requestedFields, $allowedFields);

        if ($extraFields !== []) {
            return response()->json([
                'status' => 'error',
                'message' => 'Validation failed: Unexpected fields detected.',
                'errors' => collect($extraFields)->mapWithKeys(fn ($field): array => [
                    $field => ["The $field field is not allowed."],
                ]),
            ], 422);
        }

        $validated = $request->validate([
            'first_name' => 'sometimes|required|string',
            'last_name' => 'sometimes|required|string',
            'title' => 'sometimes|nullable|string|max:120',
            'mobile' => 'nullable|string|max:20',
            'country' => 'sometimes|required|string',
            'address' => 'nullable|string',
            'state_id' => 'nullable|integer|exists:states,id',
            'postal_code' => 'nullable|string',
            'skills' => 'nullable|array|max:5',
            'skills.*' => 'string',
            'profession' => 'sometimes|nullable|array|min:1',
            'profession.*' => 'string|max:120',
            'interests' => 'sometimes|required|array|min:1',
            'interests.*' => 'required|string|max:120',
            'notify_jobs' => 'sometimes|boolean',
            'notify_publications' => 'sometimes|boolean',
            'notify_residency' => 'sometimes|boolean',
            'notify_offers' => 'sometimes|boolean',
            'current_position_id' => [
                'nullable',
                'integer',
                Rule::exists('experiences', 'company_id')->where(fn ($q) => $q->where('user_id', $request->user()->id)),
            ],
            'current_institute_id' => 'nullable|integer|exists:institutions,id',
            'about' => 'sometimes|required|string|max:2500',
        ]);

        $user = $request->user();

        $user->update(collect($validated)->only(['first_name', 'last_name', 'title', 'mobile'])->toArray());

        $profile = $user->profile()->firstOrCreate(['user_id' => $user->id]);

        $profileData = collect($validated)->only([
            'country',
            'address',
            'state_id',
            'postal_code',
            'about',
            'current_position_id',
            'notify_jobs',
            'notify_publications',
            'notify_residency',
            'notify_offers',
        ])->toArray();

        if ($request->has('profession')) {
            $profileData['profession'] = array_values(array_filter(array_map(
                static fn ($item) => trim((string) $item),
                $validated['profession'] ?? []
            )));
        }

        if ($request->has('interests')) {
            $profileData['interests'] = array_values(array_filter(array_map(
                static fn ($item) => trim((string) $item),
                $validated['interests'] ?? []
            )));
        }

        if ($request->has('skills')) {
            $profileData['skills_id'] = collect($request->skills)->map(fn ($skillName) => Skill::findOrCreateFromUserInput((string) $skillName)->id)->toArray();
        }

        if ($request->has('current_institute_id')) {
            $profileData['current_institute_id'] = $this->resolveCurrentInstituteId(
                $request,
                $validated['current_institute_id']
            );
        }

        $notificationKeys = ['notify_jobs', 'notify_publications', 'notify_residency', 'notify_offers'];
        if (array_intersect($notificationKeys, array_keys($validated)) !== []) {
            $profileData['setup_alerts_completed'] = true;
        }

        if (! empty($profileData)) {
            $profile->update($profileData);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Profile updated successfully!',
            'data' => $user->fresh()->load('profile'),
        ], 200);
    }

    public function updateImages(Request $request, ProfileImageService $profileImageService)
    {
        $request->validate([
            'profile_image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:20480',
            'cover_image' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:20480',
        ]);

        if (! $request->hasFile('profile_image') && ! $request->hasFile('cover_image')) {
            return response()->json([
                'status' => 'error',
                'message' => 'At least one image file is required.',
                'errors' => [
                    'images' => ['Please provide profile_image or cover_image.'],
                ],
            ], 422);
        }

        $user = $request->user();
        $updateData = [];

        if ($request->hasFile('profile_image')) {
            $updateData['profile_image'] = $profileImageService->storeUploaded(
                $request->file('profile_image'),
                $user->profile_image,
                'profile_photos',
            );
        }

        if ($request->hasFile('cover_image')) {
            $updateData['cover_image'] = $profileImageService->storeUploaded(
                $request->file('cover_image'),
                $user->cover_image,
                'cover_photos',
            );
        }

        if ($updateData !== []) {
            $user->update($updateData);
        }

        $user = $user->fresh();

        return response()->json([
            'status' => 'success',
            'message' => 'Profile images updated successfully!',
            'data' => [
                'profile_image' => $user->profile_image,
                'profile_image_url' => $user->profile_image_url,
                'has_verified_badge' => (bool) $user?->has_verified_badge,
                'cover_image' => $user->cover_image,
                'cover_image_url' => $user->cover_image_url,
            ],
        ], 200);
    }

    private function resolveCurrentPositionId(Request $request, mixed $currentPositionId): ?int
    {
        if (! $currentPositionId) {
            return null;
        }

        $experienceExists = Experience::query()
            ->whereKey($currentPositionId)
            ->where('user_id', $request->user()->id)
            ->exists();

        if (! $experienceExists) {
            throw ValidationException::withMessages([
                'current_position_id' => ['The selected current position is invalid.'],
            ]);
        }

        return (int) $currentPositionId;
    }

    private function resolveCurrentInstituteId(Request $request, mixed $currentInstituteId): ?int
    {
        if (! $currentInstituteId) {
            return null;
        }

        $instituteExistsForUser = Education::query()
            ->where('user_id', $request->user()->id)
            ->where('institution_id', $currentInstituteId)
            ->exists();

        if (! $instituteExistsForUser) {
            throw ValidationException::withMessages([
                'current_institute_id' => ['The selected current institute is invalid.'],
            ]);
        }

        return (int) $currentInstituteId;
    }

    public function changePassword(Request $request)
    {
        $user = $request->user();

        $rules = [
            'new_password' => [
                'required',
                'confirmed',
                Password::min(8)->mixedCase()->numbers(),
            ],
        ];

        if ($user->has_password) {
            $rules['current_password'] = 'required';
        }

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        if ($user->has_password) {
            if (! Hash::check($request->current_password, $user->password)) {
                return response()->json([
                    'status' => false,
                    'message' => 'The current password you entered is incorrect.',
                ], 400);
            }
        }

        $hadPassword = (bool) $user->has_password;

        $user->update([
            'password' => Hash::make($request->new_password),
            'has_password' => true,
        ]);

        try {
            $currentTokenId = auth('api')->payload()->get('jti');

            $otherSessions = LoginActivity::where('user_id', $user->id)
                ->where(function ($q) use ($currentTokenId): void {
                    $q->where('token_id', '!=', $currentTokenId)->orWhereNull('token_id');
                })
                ->where('is_active', true);

            $tokenIds = (clone $otherSessions)->pluck('token_id')->all();
            $otherActivityIds = (clone $otherSessions)->pluck('id')->all();
            $otherSessions->update(['is_active' => false]);

            app(RefreshTokenService::class)->revokeForActivities($otherActivityIds);

            $ttl = now()->addMinutes((int) config('jwt.rolling_window', 43200));
            foreach ($tokenIds as $tid) {
                if (is_string($tid) && $tid !== '') {
                    Cache::put("revoked_jti:{$tid}", true, $ttl);
                }
            }
        } catch (\Exception) {
        }

        app(SecurityAuditService::class)->log(
            $user,
            'password_changed',
            ['revoked_other_sessions' => true],
            'warning',
            $request,
        );

        return response()->json([
            'status' => true,
            'message' => $hadPassword ? 'Password changed successfully.' : 'Password set successfully.',
        ], 200);
    }

    /**
     * Resolve accepted connection IDs for a given user.
     *
     * @return array<int, int>
     */
    private function getAcceptedConnectionIds(int $userId): array
    {
        return Connection::query()
            ->accepted()
            ->forUser($userId)
            ->whereHas('sender', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->whereHas('receiver', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->get(['sender_id', 'receiver_id'])
            ->map(fn (Connection $connection): int => $connection->sender_id === $userId
                ? (int) $connection->receiver_id
                : (int) $connection->sender_id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Compute mutual connection count and up to 2 preview users between viewer and profile owner.
     *
     * @return array{count: int, preview: array<int, array<string, mixed>>}
     */
    private function resolveMutualConnectionsSummary(int $currentUserId, int $targetUserId): array
    {
        if ($currentUserId === $targetUserId) {
            return ['count' => 0, 'preview' => []];
        }

        $viewerIds = $this->getAcceptedConnectionIds($currentUserId);
        if ($viewerIds === []) {
            return ['count' => 0, 'preview' => []];
        }

        $targetIds = $this->getAcceptedConnectionIds($targetUserId);
        $mutualIds = array_values(array_diff(array_intersect($viewerIds, $targetIds), [$currentUserId, $targetUserId]));

        if ($mutualIds === []) {
            return ['count' => 0, 'preview' => []];
        }

        $previewUsers = User::query()
            ->whereIn('id', array_slice($mutualIds, 0, 2))
            ->whereNull('deleted_at')
            ->visibleToMembers()
            ->get(['id', 'username', 'first_name', 'last_name', 'profile_image'])
            ->map(fn (User $mutual): array => [
                'id' => $mutual->id,
                'username' => $mutual->username,
                'first_name' => $mutual->first_name,
                'last_name' => $mutual->last_name,
                'full_name' => trim("{$mutual->first_name} {$mutual->last_name}"),
                'profile_image_url' => $mutual->profile_image_url,
                'has_verified_badge' => (bool) $mutual?->has_verified_badge,
            ])
            ->values()
            ->all();

        return [
            'count' => count($mutualIds),
            'preview' => $previewUsers,
        ];
    }

    /**
     * Derive the profile setup checklist completion state from persisted database records.
     *
     * @return array<string, int|bool>
     */
    private function resolveSetupChecklist(User $user): array
    {
        return app(ProfileSetupChecklistService::class)->resolveForUser($user);
    }

    /**
     * Format the industries followed by a user for profile Interests tabs.
     */
    private function formatFollowedIndustries(User $user, ?User $viewer = null): array
    {
        $viewerFollowedIds = $viewer
            ? $viewer->followedIndustries()->pluck('industries.id')->flip()
            : collect();

        return $user->followedIndustries()
            ->with('category:id,name')
            ->withCount('followers')
            ->orderByDesc('industry_follows.created_at')
            ->get()
            ->map(fn (Industry $industry): array => $this->formatIndustrySummary(
                $industry,
                isset($viewerFollowedIds[$industry->id]),
            ))
            ->values()
            ->all();
    }

    /**
     * Suggest active industries not yet followed by the user for inline discovery on their profile.
     *
     * @return array<int, array<string, mixed>>
     */
    private function formatSuggestedIndustries(User $user): array
    {
        $followedIds = $user->followedIndustries()->pluck('industries.id')->all();

        return Industry::query()
            ->when($followedIds !== [], fn ($q) => $q->whereNotIn('id', $followedIds))
            ->where(function ($q): void {
                $q->whereIn('status', ['active', 'approved'])->orWhereNull('status');
            })
            ->whereHas('creator', fn ($q) => $q->where('is_suspended', false)->whereNull('deleted_at'))
            ->with('category:id,name')
            ->withCount('followers')
            ->orderByDesc('followers_count')
            ->orderByDesc('id')
            ->limit(6)
            ->get()
            ->map(fn (Industry $industry): array => $this->formatIndustrySummary($industry, false))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function formatIndustrySummary(Industry $industry, bool $isFollowing): array
    {
        return [
            'id' => $industry->id,
            'name' => $industry->name,
            'logo' => $industry->logo,
            'has_verified_badge' => (bool) $industry?->has_verified_badge,
            'category' => $industry->category?->name,
            'followers_count' => (int) ($industry->followers_count ?? 0),
            'is_following' => $isFollowing,
        ];
    }
}
