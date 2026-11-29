<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Connection;
use App\Models\Experience;
use App\Models\Skill;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class UserExperienceController extends Controller
{
    public function index(Request $request)
    {
        $isOwnExperience = true;

        $experiences = Experience::query()
            ->where('user_id', $request->user()->id)
            ->with('company')
            ->orderByDesc('start_date')
            ->get();

        if ($experiences->isEmpty()) {
            return response()->json([
                'status' => 'success',
                'message' => 'No experiences found',
                'is_own_experience' => $isOwnExperience,
                'data' => [],
            ]);
        }

        $grouped = $experiences
            ->groupBy('company_id')
            ->map(function ($companyExperiences): array {
                $company = $companyExperiences->first()->company;
                $latestExperience = $companyExperiences->first();

                $experiences = $companyExperiences->values()->map(fn ($experience): array => $this->formatExperience($experience));

                return [
                    'company' => $company,
                    'company_name' => $company?->name,
                    'job_type' => $latestExperience?->employment_type,
                    'period' => $this->formatCompanyPeriod($companyExperiences),
                    'summary' => $latestExperience?->employment_type && $this->formatCompanyPeriod($companyExperiences)
                        ? $latestExperience->employment_type.' • '.$this->formatCompanyPeriod($companyExperiences)
                        : null,
                    'experiences' => $experiences,
                ];
            })
            ->values();

        return response()->json([
            'status' => 'success',
            'is_own_experience' => $isOwnExperience,
            'data' => $grouped,
        ]);
    }

    public function showExperienceByUserId(Request $request, $identifier)
    {
        $viewer = auth('api')->user();

        $targetUser = User::with('profile:user_id,privacy_profile_activity')
            ->where(function ($query) use ($identifier): void {
                $query->where('username', $identifier)
                    ->orWhere('id', $identifier);
            })
            ->whereNull('deleted_at')
            ->first();

        if (! $targetUser || $targetUser->isShieldedFrom($viewer)) {
            return response()->json([
                'status' => 'error',
                'message' => 'User not found',
            ], 404);
        }

        $actualUserId = $targetUser->id;
        $isOwnExperience = $viewer && $viewer->id == $actualUserId;

        $privacy = $targetUser->profile->privacy_profile_activity ?? 'everyone';
        $canSee = $isOwnExperience;

        if (! $canSee) {
            if ($privacy === 'everyone') {
                $canSee = true;
            } elseif ($privacy === 'only_connected' && $viewer) {
                $isConnected = Connection::where('status', Connection::STATUS_ACCEPTED)
                    ->where(function ($q) use ($viewer, $actualUserId): void {
                        $q->where(function ($q1) use ($viewer, $actualUserId): void {
                            $q1->where('sender_id', $viewer->id)->where('receiver_id', $actualUserId);
                        })->orWhere(function ($q2) use ($viewer, $actualUserId): void {
                            $q2->where('sender_id', $actualUserId)->where('receiver_id', $viewer->id);
                        });
                    })
                    ->whereHas('sender', fn ($q) => $q->whereNull('deleted_at'))
                    ->whereHas('receiver', fn ($q) => $q->whereNull('deleted_at'))
                    ->exists();

                if ($isConnected) {
                    $canSee = true;
                }
            }
        }

        if (! $canSee) {
            return response()->json([
                'status' => 'success',
                'is_own_experience' => $isOwnExperience,
                'is_private_profile' => true,
                'data' => [],
            ]);
        }

        $experiences = Experience::query()
            ->where('user_id', $actualUserId)
            ->with('company')
            ->orderByDesc('start_date')
            ->get();

        if ($experiences->isEmpty()) {
            return response()->json([
                'status' => 'success',
                'message' => 'No experiences found',
                'is_own_experience' => $isOwnExperience,
                'data' => [],
            ]);
        }

        $grouped = $experiences
            ->groupBy('company_id')
            ->map(function ($companyExperiences): array {
                $company = $companyExperiences->first()->company;
                $latestExperience = $companyExperiences->first();

                $experiences = $companyExperiences->values()->map(fn ($experience): array => $this->formatExperience($experience));

                return [
                    'company' => $company,
                    'company_name' => $company?->name,
                    'job_type' => $latestExperience?->employment_type,
                    'period' => $this->formatCompanyPeriod($companyExperiences),
                    'summary' => $latestExperience?->employment_type && $this->formatCompanyPeriod($companyExperiences)
                        ? $latestExperience->employment_type.' • '.$this->formatCompanyPeriod($companyExperiences)
                        : null,
                    'experiences' => $experiences,
                ];
            })
            ->values();

        return response()->json([
            'status' => 'success',
            'is_own_experience' => $isOwnExperience,
            'data' => $grouped,
        ]);
    }

    private function formatExperience(Experience $experience): array
    {
        $companyName = $experience->company?->name;
        $experience->unsetRelation('company');

        $endDate = $experience->is_current ? now() : $experience->end_date;
        $startingDate = $experience->start_date?->format('M Y');
        $endingDate = $experience->is_current
            ? 'Present'
            : $experience->end_date?->format('M Y');
        $statusLabel = $experience->is_current ? 'Still working' : 'Completed';
        $totalTime = $this->formatDuration($experience->start_date, $endDate);

        return [
            ...$experience->toArray(),
            'experience_title' => $experience->title,
            'company_name' => $companyName,
            'start_date' => $startingDate,
            'starting_date' => $startingDate,
            'end_date' => $endingDate,
            'ending_date' => $endingDate,
            'status' => $experience->is_current ? 'Present' : 'Ended',
            'status_label' => $statusLabel,
            'duration' => $totalTime,
            'total_time' => $totalTime,
            'timeline' => $startingDate && $totalTime
                ? $experience->is_current
                ? $startingDate.' • '.$statusLabel.' • '.$totalTime
                : $startingDate.' • '.$endingDate.' • '.$totalTime
                : null,
        ];
    }

    private function formatCompanyPeriod(Collection $companyExperiences): ?string
    {
        $startDate = $companyExperiences->last()->start_date;
        $latestExperience = $companyExperiences->first();
        $endDate = $latestExperience->is_current ? now() : $latestExperience->end_date;

        return $this->formatDuration($startDate, $endDate);
    }

    private function formatDuration(?Carbon $startDate, ?Carbon $endDate): ?string
    {
        if (! $startDate instanceof Carbon || ! $endDate instanceof Carbon) {
            return null;
        }

        $months = $startDate->diffInMonths($endDate);
        $years = intdiv($months, 12);
        $remainingMonths = $months % 12;
        $parts = [];

        if ($years > 0) {
            $parts[] = $years.' year'.($years === 1 ? '' : 's');
        }

        if ($remainingMonths > 0) {
            $parts[] = $remainingMonths.' month'.($remainingMonths === 1 ? '' : 's');
        }

        if ($parts === []) {
            return 'Less than a month';
        }

        return implode(' ', $parts);
    }

    public function companySuggestions(Request $request)
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:100',
        ]);

        $search = trim((string) ($validated['search'] ?? ''));

        $companies = Company::query()
            ->where('is_verified', true)
            ->select(['id', 'name'])
            ->when($search !== '', function ($query) use ($search): void {
                $query->where('name', 'like', "%{$search}%");
            })
            ->orderBy('name')
            ->get();

        return response()->json([
            'status' => 'success',
            'count' => $companies->count(),
            'data' => $companies,
        ]);
    }

    public function skillSuggestions(Request $request)
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:100',
        ]);

        $search = trim((string) ($validated['search'] ?? ''));

        $skills = Skill::query()
            ->where('is_verified', true)
            ->select(['id', 'name'])
            ->when($search !== '', function ($query) use ($search): void {
                $query->where('name', 'like', "%{$search}%");
            })
            ->orderBy('name')
            ->get();

        return response()->json([
            'status' => 'success',
            'count' => $skills->count(),
            'data' => $skills,
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'title' => 'required|string|max:255',
            'company_name' => 'required|string|max:255',
            'employment_type' => 'nullable|string',
            'location' => 'nullable|string',
            'location_type' => 'nullable|string',

            'start_month' => 'required|string|in:January,February,March,April,May,June,July,August,September,October,November,December',

            'start_year' => [
                'required',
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

            'is_current' => 'required|boolean',

            'end_month' => 'required_if:is_current,false,0|nullable|string|in:January,February,March,April,May,June,July,August,September,October,November,December',

            'end_year' => [
                'required_if:is_current,false,0',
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

            // 'start_month' => 'required|string|in:January,February,March,April,May,June,July,August,September,October,November,December',
            // 'start_year' => 'required|integer|min:1900|max:'.(date('Y') + 10),
            // 'is_current' => 'required|boolean',
            // 'end_month' => 'required_if:is_current,false,0|nullable|string|in:January,February,March,April,May,June,July,August,September,October,November,December',
            // 'end_year' => 'required_if:is_current,false,0|nullable|integer|min:1900|max:'.(date('Y') + 10),
            'description' => 'nullable|string',
            'skills' => 'nullable|array',
            'skills.*' => 'string|distinct',
        ]);

        $startDate = Carbon::parse($request->start_month.' '.$request->start_year)->startOfMonth();
        $endDate = null;

        if (! $request->is_current) {
            $endDate = Carbon::parse($request->end_month.' '.$request->end_year)->startOfMonth();

            if ($endDate->lt($startDate)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'End date cannot be earlier than start date.',
                ], 422);
            }
        }

        $company = Company::findOrCreateFromUserInput((string) $request->company_name);

        $skillIds = [];
        if ($request->has('skills')) {
            foreach ($request->skills as $skillName) {
                $skill = Skill::findOrCreateFromUserInput((string) $skillName);
                $skillIds[] = $skill->id;
            }
        }

        $experience = Experience::create([
            'user_id' => auth()->id(),
            'company_id' => $company->id,
            'title' => $request->title,
            'employment_type' => $request->employment_type,
            'location' => $request->location,
            'location_type' => $request->location_type,
            'start_date' => $startDate,
            'end_date' => $endDate,
            'is_current' => $request->is_current,
            'description' => $request->description,
            'skills_id' => $skillIds,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Experience added successfully',
            'data' => $experience->load('company'),
        ], 201);
    }

    public function edit(Request $request, $id)
    {
        $experience = Experience::query()
            ->where('user_id', $request->user()->id)
            ->with('company')
            ->find($id);

        if (! $experience) {
            return response()->json([
                'status' => 'error',
                'message' => 'Experience not found',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                ...$experience->toArray(),
                'company_name' => $experience->company?->name,
                'start_month' => $experience->start_date?->format('F'),
                'start_year' => $experience->start_date?->format('Y'),
                'end_month' => $experience->end_date?->format('F'),
                'end_year' => $experience->end_date?->format('Y'),
            ],
        ]);
    }

    public function update(Request $request, $id)
    {
        $experience = Experience::query()
            ->where('user_id', $request->user()->id)
            ->find($id);

        if (! $experience) {
            return response()->json([
                'status' => 'error',
                'message' => 'Experience not found',
            ], 404);
        }

        $validated = $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'company_name' => 'sometimes|required|string|max:255',
            'employment_type' => 'nullable|string',
            'location' => 'nullable|string',
            'location_type' => 'nullable|string',

            'start_month' => 'required|string|in:January,February,March,April,May,June,July,August,September,October,November,December',

            'start_year' => [
                'required',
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

            'is_current' => 'required|boolean',

            'end_month' => 'required_if:is_current,false,0|nullable|string|in:January,February,March,April,May,June,July,August,September,October,November,December',

            'end_year' => [
                'required_if:is_current,false,0',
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

            // 'start_month' => 'sometimes|required|string|in:January,February,March,April,May,June,July,August,September,October,November,December',
            // 'start_year' => 'sometimes|required|digits:4',
            // 'end_month' => 'required_if:is_current,false,0|nullable|string|in:January,February,March,April,May,June,July,August,September,October,November,December',
            // 'end_year' => 'required_if:is_current,false,0|nullable|digits:4',
            // 'is_current' => 'sometimes|required|boolean',

            'description' => 'nullable|string',
            'skills' => 'nullable|array',
            'skills.*' => 'string|distinct',
        ]);

        $updateData = [
            'title' => $validated['title'] ?? $experience->title,
            'employment_type' => array_key_exists('employment_type', $validated)
                ? $validated['employment_type']
                : $experience->employment_type,
            'location' => array_key_exists('location', $validated)
                ? $validated['location']
                : $experience->location,
            'location_type' => array_key_exists('location_type', $validated)
                ? $validated['location_type']
                : $experience->location_type,
            'description' => array_key_exists('description', $validated)
                ? $validated['description']
                : $experience->description,
        ];

        if (isset($validated['company_name'])) {
            $company = Company::findOrCreateFromUserInput((string) $validated['company_name']);
            $updateData['company_id'] = $company->id;
        }

        if (isset($validated['start_month']) || isset($validated['start_year'])) {
            $month = $validated['start_month'] ?? Carbon::parse($experience->start_date)->format('F');
            $year = $validated['start_year'] ?? Carbon::parse($experience->start_date)->format('Y');
            $updateData['start_date'] = Carbon::parse("$month $year")->startOfMonth();
        }

        $isCurrent = isset($validated['is_current']) ? (bool) $validated['is_current'] : $experience->is_current;
        $updateData['is_current'] = $isCurrent;

        if ($isCurrent) {
            $updateData['end_date'] = null;
        } else {
            if (isset($validated['end_month']) || isset($validated['end_year'])) {
                $eMonth = $validated['end_month'] ?? ($experience->end_date ? Carbon::parse($experience->end_date)->format('F') : 'January');
                $eYear = $validated['end_year'] ?? ($experience->end_date ? Carbon::parse($experience->end_date)->format('Y') : date('Y'));
                $updateData['end_date'] = Carbon::parse("$eMonth $eYear")->startOfMonth();
            }
        }

        $finalStart = $updateData['start_date'] ?? $experience->start_date;
        $finalEnd = $updateData['end_date'] ?? $experience->end_date;

        if (! $isCurrent && $finalStart && $finalEnd) {
            if (Carbon::parse($finalEnd)->lt(Carbon::parse($finalStart))) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'End date cannot be earlier than start date.',
                ], 422);
            }
        }

        if (isset($validated['skills'])) {
            $skillIds = [];
            foreach ($validated['skills'] as $skillName) {
                $skill = Skill::findOrCreateFromUserInput((string) $skillName);
                $skillIds[] = $skill->id;
            }
            $updateData['skills_id'] = $skillIds;
        }

        $experience->update($updateData);

        return response()->json([
            'status' => 'success',
            'message' => 'Experience updated successfully',
            'data' => $experience->fresh()->load('company'),
        ]);
    }

    public function destroy(Request $request, $id)
    {
        $experience = Experience::query()
            ->where('user_id', $request->user()->id)
            ->find($id);

        if (! $experience) {
            return response()->json([
                'status' => 'error',
                'message' => 'Experience not found',
            ], 404);
        }

        $user = $request->user();
        $deletedCompanyId = $experience->company_id;
        $experience->delete();

        $profile = $user->profile;
        if ($profile && (int) $profile->current_position_id === (int) $deletedCompanyId) {
            $hasSameCompanyExperience = Experience::query()
                ->where('user_id', $user->id)
                ->where('company_id', $deletedCompanyId)
                ->exists();

            if (! $hasSameCompanyExperience) {
                $fallbackCompanyId = Experience::query()
                    ->where('user_id', $user->id)
                    ->orderByDesc('is_current')
                    ->orderByDesc('start_date')
                    ->value('company_id');

                $profile->update([
                    'current_position_id' => $fallbackCompanyId,
                ]);
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Experience deleted successfully',
        ]);
    }
}
