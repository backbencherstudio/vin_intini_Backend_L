<?php

namespace App\Http\Controllers\Admin\Api;

use App\Enums\PlanType;
use App\Http\Controllers\Controller;
use App\Models\AdCampaign;
use App\Models\Comment;
use App\Models\Connection;
use App\Models\Conversation;
use App\Models\DeletedAccountLog;
use App\Models\Education;
use App\Models\EmailChangeRequest;
use App\Models\Experience;
use App\Models\FcmToken;
use App\Models\GroupUser;
use App\Models\IndustryFollow;
use App\Models\IndustryJobApplication;
use App\Models\IndustryJobPost;
use App\Models\IndustryProduct;
use App\Models\LoginActivity;
use App\Models\Message;
use App\Models\Post;
use App\Models\PostLike;
use App\Models\PostMedia;
use App\Models\Publication;
use App\Models\Reply;
use App\Models\Scopes\VisiblePostScope;
use App\Models\SecurityAuditLog;
use App\Models\Skill;
use App\Models\SocialAccount;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserBlock;
use App\Models\UserFollow;
use App\Models\UserJobPreference;
use App\Models\UserReport;
use App\Notifications\OnboardingReminderNotification;
use App\Services\Account\AccountPurgeService;
use App\Services\Safety\AccountModerationService;
use App\Services\Security\SecurityAuditService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class UserManagementController extends Controller
{
    /** Shortest suspension reason accepted; the member is shown it. */
    public const MIN_SUSPENSION_REASON_LENGTH = 5;

    public const STATUSES = ['all', 'active', 'suspended', 'deletion_pending', 'incomplete'];

    /** Hours before another onboarding reminder may be sent to the same person. */
    public const REMINDER_COOLDOWN_HOURS = 24;

    public const SORTS = ['newest', 'oldest', 'name_asc', 'name_desc', 'last_active'];

    /** Most rows one export may contain. */
    public const EXPORT_LIMIT = 10000;

    /**
     * Unified list endpoint supporting tier filtering via ?type=basic|premium|pro_industry|all.
     */
    public function index(Request $request): JsonResponse
    {
        return $this->getUsersByTier($request, $this->resolveTier($request));
    }

    /**
     * Download every user matching the current filters as CSV, not just one page.
     */
    public function export(Request $request): StreamedResponse
    {
        $tier = $this->resolveTier($request);
        $filters = $this->validatedListFilters($request);
        $query = $this->filteredUserQuery($tier, $filters);
        $total = (clone $query)->count();

        app(SecurityAuditService::class)->log($request->user(), 'admin.users.exported', [
            'tier' => $tier,
            'filters' => $filters,
            'rows' => min($total, self::EXPORT_LIMIT),
        ], 'warning', $request);

        $fileName = 'users-'.$tier.'-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($query): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['ID', 'Name', 'Email', 'Username', 'Tier', 'Plan', 'Company', 'Status', 'Joined', 'Last sign-in', 'Open reports']);

            $query->limit(self::EXPORT_LIMIT)->lazy(500)->each(function (User $user) use ($out): void {
                $row = $this->formatUserListRow($user, 0, 'all');
                fputcsv($out, array_map([$this, 'csvSafe'], [
                    $row['id'],
                    $row['full_name'],
                    $row['email'],
                    $row['username'],
                    $row['tier'],
                    $row['plan']['name'] ?? '',
                    $row['company']['name'] ?? '',
                    $row['status'],
                    $row['joined_at'],
                    $row['last_active_at'] ?? '',
                    $row['open_reports_against'],
                ]));
            });

            fclose($out);
        }, $fileName, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'X-Export-Total' => (string) $total,
            'X-Export-Limit' => (string) self::EXPORT_LIMIT,
        ]);
    }

    /**
     * Keep spreadsheet apps from running a cell as a formula (CSV injection).
     */
    private function csvSafe(mixed $value): string
    {
        $value = (string) ($value ?? '');

        return preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value;
    }

    private function resolveTier(Request $request): string
    {
        $type = str_replace('-', '_', strtolower((string) $request->input('type', 'all')));

        if ($type === 'industry' || $type === 'pro_industry') {
            return 'pro_industry';
        }

        return in_array($type, ['basic', 'premium', 'all'], true) ? $type : 'all';
    }

    /**
     * @return array{search: string, status: string, sort: string}
     */
    private function validatedListFilters(Request $request): array
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', Rule::in(self::STATUSES)],
            'sort' => ['nullable', 'string', Rule::in(self::SORTS)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return [
            'search' => trim((string) ($validated['search'] ?? '')),
            'status' => $validated['status'] ?? 'all',
            'sort' => $validated['sort'] ?? 'newest',
        ];
    }

    /**
     * The list query shared by the table and the export.
     *
     * @param  array{search: string, status: string, sort: string}  $filters
     */
    private function filteredUserQuery(string $tier, array $filters): Builder
    {
        // Incomplete sign-ups have no profile yet, so they live outside the member directory.
        // They have no plan either, so a plan tab never narrows them.
        $incomplete = $filters['status'] === 'incomplete';
        $query = $filters['status'] === 'deletion_pending'
            ? $this->buildBaseUserQuery(null)
            : $this->buildBaseUserQuery(! $incomplete);
        if (! $incomplete) {
            $this->applyTierScope($query, $tier);
        }
        $this->applySearch($query, $filters['search']);
        $this->applyStatusFilter($query, $filters['status']);

        $query->select('users.*')
            ->addSelect([
                'last_login_at' => LoginActivity::query()
                    ->select('login_at')
                    ->whereColumn('login_activities.user_id', 'users.id')
                    ->latest('login_at')
                    ->limit(1),
                'open_reports_against_count' => UserReport::query()
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('user_reports.reported_user_id', 'users.id')
                    ->whereIn('status', UserReport::OPEN_STATUSES),
            ])
            ->with(['profile.state', 'subscriptions.plan', 'industry', 'socialAccounts:id,user_id,provider']);

        match ($filters['sort']) {
            'oldest' => $query->oldest('users.id'),
            'name_asc' => $query->orderBy('users.first_name')->orderBy('users.last_name')->orderBy('users.id'),
            'name_desc' => $query->orderByDesc('users.first_name')->orderByDesc('users.last_name')->orderByDesc('users.id'),
            'last_active' => $query->orderByRaw('last_login_at IS NULL')->orderByDesc('last_login_at')->orderByDesc('users.id'),
            default => $query->latest('users.id'),
        };

        return $query;
    }

    /**
     * Display detailed user data for admin inspection (view-only).
     */
    public function show(int $id): JsonResponse
    {
        /** @var User $user */
        $user = User::withTrashed()
            ->with([
                'roles',
                'profile.state',
                'profile.currentPosition',
                'profile.currentInstitute',
                'educations.institution',
                'experiences.company',
                'subscriptions.plan',
                'industry',
            ])
            ->findOrFail($id);

        $tier = $user->tier;

        $formatLogoUrl = function (?string $logo): ?string {
            if (! $logo) {
                return null;
            }
            if (preg_match('/^https?:\/\//i', $logo)) {
                return $logo;
            }

            return asset('storage/'.ltrim($logo, '/'));
        };

        $formatDuration = function ($startDate, $endDate, bool $isCurrent): ?string {
            if (! $startDate) {
                return null;
            }
            $start = Carbon::parse($startDate);
            $end = ($isCurrent || ! $endDate) ? now() : Carbon::parse($endDate);
            $diff = $start->diff($end);
            $parts = [];
            if ($diff->y > 0) {
                $parts[] = $diff->y.' '.($diff->y === 1 ? 'year' : 'years');
            }
            if ($diff->m > 0) {
                $parts[] = $diff->m.' '.($diff->m === 1 ? 'month' : 'months');
            }

            return implode(' ', $parts) ?: '1 month';
        };

        $skills = [];
        if (! empty($user->profile?->skills_id) && is_array($user->profile->skills_id)) {
            $skills = Skill::query()
                ->whereIn('id', $user->profile->skills_id)
                ->orderBy('name')
                ->get(['id', 'name'])
                ->toArray();
        }

        $state = $user->profile?->state?->name;
        $country = $user->profile?->country;
        $location = trim(implode(', ', array_filter([$state, $country]))) ?: null;

        $activeSub = $user->activeSubscription() ?? $user->subscriptions->sortByDesc('id')->first();
        $subData = $activeSub ? [
            'is_subscribed' => $activeSub->grantsAccess(),
            'is_complimentary' => $activeSub->isComplimentary(),
            'grant_note' => $activeSub->grant_note,
            'id' => $activeSub->id,
            'plan_id' => $activeSub->plan_id,
            'plan_name' => $activeSub->plan?->name,
            'plan_type' => $activeSub->plan?->plan_type instanceof PlanType ? $activeSub->plan->plan_type->value : $activeSub->plan?->plan_type,
            'billing_rate' => $activeSub->plan?->billing_rate,
            'billing_cycle' => $activeSub->plan?->billing_cycle,
            'status' => $activeSub->status,
            'current_period_start' => $activeSub->current_period_start?->toIso8601String(),
            'current_period_end' => $activeSub->current_period_end?->toIso8601String(),
            'cancel_at_period_end' => (bool) $activeSub->cancel_at_period_end,
            'features' => $activeSub->plan?->features ?? [],
        ] : [
            'is_subscribed' => false,
        ];

        $industryData = $user->industry ? [
            'id' => $user->industry->id,
            'name' => $user->industry->name,
            'slug' => $user->industry->slug,
            'industry' => $user->industry->industry,
            'website' => $user->industry->website,
            'address' => $user->industry->address,
            'company_size' => $user->industry->company_size,
            'tagline' => $user->industry->tagline,
            'description' => $user->industry->description,
            'logo' => $user->industry->logo,
            'cover_image' => $user->industry->cover_image,
            'views_count' => $user->industry->views_count,
            'created_at' => $user->industry->created_at?->toIso8601String(),
        ] : null;

        $connectionsCount = Connection::forUser($user->id)->accepted()->count();
        $followersCount = $user->followers()->count();
        $followingCount = $user->following()->count();
        $postsCount = $user->posts()->withoutGlobalScope(VisiblePostScope::class)->count();
        $commentsCount = $user->comments()->count();

        // Top-right banner badges (current company & graduated institution)
        $currentCompany = $user->profile?->currentPosition
            ?? $user->experiences->where('is_current', true)->first()?->company
            ?? $user->experiences->first()?->company;

        $graduatedInstitute = $user->profile?->currentInstitute
            ?? $user->educations->first()?->institution;

        $currentCompanyData = $currentCompany ? [
            'id' => $currentCompany->id,
            'name' => $currentCompany->name,
            'company_name' => $currentCompany->name,
            'logo' => $formatLogoUrl($currentCompany->logo),
            'logo_url' => $formatLogoUrl($currentCompany->logo),
            'website' => $currentCompany->website,
        ] : null;

        $graduatedInstituteData = $graduatedInstitute ? [
            'id' => $graduatedInstitute->id,
            'name' => $graduatedInstitute->name,
            'institution_name' => $graduatedInstitute->name,
            'logo' => $formatLogoUrl($graduatedInstitute->logo),
            'logo_url' => $formatLogoUrl($graduatedInstitute->logo),
            'website' => $graduatedInstitute->website,
        ] : null;

        // What the member set on their own profile (user_profiles), with no fallback, for the About card.
        $profileCompany = $user->profile?->currentPosition;
        $profileInstitute = $user->profile?->currentInstitute;
        $profileCompanyData = $profileCompany ? [
            'id' => $profileCompany->id,
            'name' => $profileCompany->name,
            'company_name' => $profileCompany->name,
            'logo' => $formatLogoUrl($profileCompany->logo),
            'logo_url' => $formatLogoUrl($profileCompany->logo),
            'website' => $profileCompany->website,
        ] : null;
        $profileInstituteData = $profileInstitute ? [
            'id' => $profileInstitute->id,
            'name' => $profileInstitute->name,
            'institution_name' => $profileInstitute->name,
            'logo' => $formatLogoUrl($profileInstitute->logo),
            'logo_url' => $formatLogoUrl($profileInstitute->logo),
            'website' => $profileInstitute->website,
        ] : null;

        // Activity: Recent posts & comments
        $recentPosts = $user->posts()
            ->withoutGlobalScope(VisiblePostScope::class)
            ->with('media')
            ->latest('id')
            ->take(10)
            ->get();

        $recentComments = $user->comments()
            ->with(['post' => fn ($q) => $q->withoutGlobalScope(VisiblePostScope::class)])
            ->latest('id')
            ->take(10)
            ->get();

        $lastLogin = LoginActivity::where('user_id', $user->id)->latest('login_at')->first();
        $activeSessions = LoginActivity::where('user_id', $user->id)->where('is_active', true)->count();

        $moderationData = [
            'reports_against' => UserReport::where('reported_user_id', $user->id)->count(),
            'open_reports_against' => UserReport::where('reported_user_id', $user->id)
                ->whereIn('status', [UserReport::STATUS_PENDING, UserReport::STATUS_REVIEWED])
                ->count(),
            'hidden_posts' => $user->posts()->withoutGlobalScope(VisiblePostScope::class)->whereNotNull('hidden_at')->count(),
        ];

        $insights = $this->buildInsightsSummary($user);

        $authorName = trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->username ?? 'User');
        $authorAvatar = $user->profile_image_url;
        $authorTitle = $user->title;

        $postsData = $recentPosts->map(fn (Post $post): array => [
            'id' => $post->id,
            'description' => $post->description,
            'excerpt' => $post->plainTextExcerpt(220),
            'created_at' => $post->created_at?->diffForHumans(),
            'created_at_formatted' => $this->displayTime($post->created_at, 'd M Y, h:i A'),
            'created_at_iso' => $post->created_at?->toIso8601String(),
            'total_like' => (int) ($post->total_like ?? 0),
            'total_comment' => (int) ($post->total_comment ?? 0),
            'is_hidden' => $post->isHidden(),
            'author' => [
                'id' => $user->id,
                'name' => $authorName,
                'title' => $authorTitle,
                'avatar' => $authorAvatar,
            ],
            'media' => $post->media->map(fn (PostMedia $media): array => [
                'id' => $media->id,
                'url' => $media->url,
                'type' => $media->type,
                'sort_order' => $media->order,
            ])->values()->toArray(),
        ]);

        $commentsData = $recentComments->map(fn (Comment $comment): array => [
            'id' => $comment->id,
            'post_id' => $comment->post_id,
            'comment' => $comment->comment,
            'image_url' => $comment->image_url,
            'like_count' => (int) ($comment->like_count ?? 0),
            'reply_count' => (int) ($comment->reply_count ?? 0),
            'created_at' => $comment->created_at?->diffForHumans(),
            'created_at_formatted' => $this->displayTime($comment->created_at, 'd M Y, h:i A'),
            'created_at_iso' => $comment->created_at?->toIso8601String(),
            'post' => $comment->post ? [
                'id' => $comment->post->id,
                'description_snippet' => $comment->post->plainTextExcerpt(100),
                'is_hidden' => $comment->post->isHidden(),
            ] : null,
        ]);

        $experiences = $user->experiences->map(function (Experience $exp) use ($user, $formatLogoUrl, $formatDuration): array {
            $startFormatted = $exp->start_date ? Carbon::parse($exp->start_date)->format('M Y') : null;
            $endFormatted = $exp->is_current ? 'Still working' : ($exp->end_date ? Carbon::parse($exp->end_date)->format('M Y') : null);
            $duration = $formatDuration($exp->start_date, $exp->end_date, (bool) $exp->is_current);

            $periodParts = array_filter([$startFormatted, $endFormatted, $duration]);
            $formattedPeriod = implode(' • ', $periodParts);

            $jobTypeWithDuration = trim(implode(' • ', array_filter([$exp->employment_type, $duration])));

            $locParts = array_filter([$exp->location, $user->profile?->country, $exp->location_type]);
            $formattedLocation = implode(' • ', $locParts);

            return [
                'id' => $exp->id,
                'company_id' => $exp->company_id,
                'company_name' => $exp->company?->name,
                'company_logo_url' => $formatLogoUrl($exp->company?->logo),
                'company' => $exp->company ? [
                    'id' => $exp->company->id,
                    'name' => $exp->company->name,
                    'logo' => $formatLogoUrl($exp->company->logo),
                    'website' => $exp->company->website,
                ] : null,
                'title' => $exp->title,
                'employment_type' => $exp->employment_type,
                'job_type_with_period' => $jobTypeWithDuration ?: null,
                'start_date' => $exp->start_date?->format('Y-m-d'),
                'start_date_formatted' => $startFormatted,
                'end_date' => $exp->end_date?->format('Y-m-d'),
                'end_date_formatted' => $endFormatted,
                'duration' => $duration,
                'formatted_period' => $formattedPeriod ?: null,
                'is_current' => (bool) $exp->is_current,
                'location' => $exp->location,
                'country' => $user->profile?->country,
                'location_type' => $exp->location_type,
                'formatted_location' => $formattedLocation ?: null,
                'description' => $exp->description,
                'skills' => $exp->skills_data,
            ];
        });

        $educations = $user->educations->map(function (Education $edu) use ($formatLogoUrl): array {
            $startYear = $edu->start_year;
            $endYear = $edu->is_current ? 'Present' : $edu->end_year;
            $formattedPeriod = trim(implode(' • ', array_filter([$startYear, $endYear])));
            $degreeWithField = trim(implode(' • ', array_filter([$edu->degree, $edu->field_study])));

            return [
                'id' => $edu->id,
                'institution_id' => $edu->institution_id,
                'institution_name' => $edu->institution?->name,
                'institution_logo_url' => $formatLogoUrl($edu->institution?->logo),
                'institution' => $edu->institution ? [
                    'id' => $edu->institution->id,
                    'name' => $edu->institution->name,
                    'logo' => $formatLogoUrl($edu->institution->logo),
                    'website' => $edu->institution->website,
                ] : null,
                'degree' => $edu->degree,
                'field_study' => $edu->field_study,
                'degree_with_field' => $degreeWithField ?: null,
                'start_month' => $edu->start_month,
                'start_year' => $edu->start_year,
                'end_month' => $edu->end_month,
                'end_year' => $edu->end_year,
                'formatted_period' => $formattedPeriod ?: null,
                'grade' => $edu->grade,
                'description' => $edu->description,
                'activities' => $edu->activities,
                'is_current' => (bool) $edu->is_current,
                'skills' => $edu->skills_data,
            ];
        });

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $user->id,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'full_name' => trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->username ?: $user->email),
                'username' => $user->username,
                'title' => $user->title,
                'about' => $user->profile?->about,
                'email' => $user->email,
                'mobile' => $user->mobile,
                'profile_image_url' => $user->profile_image_url,
                'cover_image_url' => $user->cover_image_url,
                'is_verified' => (bool) $user->is_verified,
                'email_verified_at' => $this->displayTime($user->email_verified_at, 'd M Y, h:i A'),
                'is_suspended' => (bool) $user->is_suspended,
                'status' => $user->purged_at ? 'closed' : ($user->trashed() ? 'deleted' : ($user->is_suspended ? 'suspended' : ($user->profile === null ? 'incomplete' : 'active'))),
                'email_verified' => (bool) $user->is_verified,
                'is_purged' => $user->purged_at !== null,
                'purged_at' => $this->displayTime($user->purged_at, 'd M Y, h:i A'),
                'onboarding_complete' => $user->profile !== null,
                'suspended_at' => $this->displayTime($user->suspended_at, 'd M Y, h:i A'),
                'suspension_reason' => $user->suspension_reason,
                'is_deleted' => $user->trashed(),
                'deleted_at' => $this->displayTime($user->deleted_at, 'd M Y, h:i A'),
                'is_admin' => $user->hasRole('admin'),
                'has_password' => (bool) $user->has_password,
                'pending_email_change' => ($pendingEmailChange = EmailChangeRequest::query()->pending()->where('user_id', $user->id)->latest('id')->first())
                    ? UserAccountAccessController::presentPending($pendingEmailChange)
                    : null,
                'last_login' => $lastLogin ? [
                    'at' => $this->displayTime($lastLogin->login_at, 'd M Y, h:i A'),
                    'at_human' => $lastLogin->login_at?->diffForHumans(),
                    'device' => $lastLogin->device,
                    'browser' => $lastLogin->browser,
                    'location' => $lastLogin->location,
                    'ip_address' => $lastLogin->ip_address,
                ] : null,
                'active_sessions' => $activeSessions,
                'moderation' => $moderationData,
                ...$insights,
                'tier' => $tier,
                'location' => $location,
                'total_connections' => $connectionsCount,
                'current_company' => $currentCompanyData,
                'graduated_institution' => $graduatedInstituteData,
                'member_since' => $this->displayTime($user->created_at, 'd M Y'),
                'terms_accepted_at' => $this->displayTime($user->terms_accepted_at, 'd M Y, h:i A'),
                'created_at' => $user->created_at?->toIso8601String(),
                'stats' => [
                    'posts_count' => $postsCount,
                    'comments_count' => $commentsCount,
                    'connections_count' => $connectionsCount,
                    'followers_count' => $followersCount,
                    'following_count' => $followingCount,
                ],
                'activity' => [
                    'total_posts' => $postsCount,
                    'total_comments' => $commentsCount,
                    'posts' => $postsData,
                    'comments' => $commentsData,
                ],
                'profile' => $user->profile ? [
                    'about' => $user->profile->about,
                    'country' => $user->profile->country,
                    'address' => $user->profile->address,
                    'postal_code' => $user->profile->postal_code,
                    'state' => $user->profile->state ? [
                        'id' => $user->profile->state->id,
                        'name' => $user->profile->state->name,
                    ] : null,
                    'profession' => $user->profile->profession,
                    'interests' => $user->profile->interests,
                    'highest_degree' => $user->profile->highest_degree,
                    'study_category' => $user->profile->study_category,
                    'field_study' => $user->profile->field_study,
                    'institution' => $user->profile->institution,
                    'graduation_year' => $user->profile->graduation_year,
                    'skills' => $skills,
                    'current_position' => $profileCompanyData,
                    'current_institute' => $profileInstituteData,
                ] : null,
                'experiences' => $experiences,
                'educations' => $educations,
                'subscription' => $subData,
                'industry' => $industryData,
            ],
        ], 200);
    }

    /**
     * Account security, privacy, preferences, messaging metadata, and per-section
     * totals for the admin "User details" view.
     *
     * @return array<string, mixed>
     */
    private function buildInsightsSummary(User $user): array
    {
        $profile = $user->profile;
        $jobPreference = UserJobPreference::with(['state', 'city'])->where('user_id', $user->id)->latest('id')->first();
        $deletionRequest = DeletedAccountLog::where('user_id', $user->id)->latest('id')->first();
        $lastMessageAt = Message::where('sender_id', $user->id)->max('created_at');
        $openStatuses = [UserReport::STATUS_PENDING, UserReport::STATUS_REVIEWED];

        return [
            'security' => [
                'has_password' => (bool) $user->has_password,
                'two_factor_enabled' => $user->two_factor_confirmed_at !== null,
                'two_factor_enabled_at' => $this->displayTime($user->two_factor_confirmed_at, 'd M Y, h:i A'),
                'recovery_email' => $user->recovery_email,
                'recovery_email_verified' => $user->recovery_email_verified_at !== null,
                'linked_accounts' => SocialAccount::where('user_id', $user->id)->pluck('provider')->unique()->values(),
                'push_devices' => FcmToken::where('user_id', $user->id)->count(),
                'billing_customer_id' => $user->stripe_customer_id,
            ],
            'privacy' => $profile ? [
                'profile_visibility' => $profile->privacy_profile_visibility,
                'activity_visibility' => $profile->privacy_profile_activity,
                'notify_jobs' => (bool) $profile->notify_jobs,
                'notify_publications' => (bool) $profile->notify_publications,
                'notify_residency' => (bool) $profile->notify_residency,
                'notify_offers' => (bool) $profile->notify_offers,
            ] : null,
            'job_preference' => $jobPreference ? [
                'job_title' => $jobPreference->job_title,
                'position' => $jobPreference->position,
                'category' => $jobPreference->category,
                'work_mode' => $jobPreference->work_mode,
                'employment_type' => $jobPreference->employment_type,
                'level' => $jobPreference->level,
                'experience' => $jobPreference->experience,
                'salary' => $jobPreference->salary_min || $jobPreference->salary_max
                    ? trim(($jobPreference->salary_min ?? '?').' – '.($jobPreference->salary_max ?? '?').' '.($jobPreference->salary_type ?? ''))
                    : null,
                'location' => trim(implode(', ', array_filter([$jobPreference->city?->name, $jobPreference->state?->name]))) ?: null,
            ] : null,
            'deletion_request' => $deletionRequest ? [
                'reason' => $deletionRequest->reason,
                'requested_at' => $deletionRequest->requested_at ? $this->displayTime(Carbon::parse($deletionRequest->requested_at), 'd M Y, h:i A') : null,
                'permanent_delete_at' => $deletionRequest->permanent_delete_at ? $this->displayTime(Carbon::parse($deletionRequest->permanent_delete_at), 'd M Y') : null,
            ] : null,
            'messaging' => [
                'conversations' => Conversation::where('user_id_1', $user->id)->orWhere('user_id_2', $user->id)->count(),
                'messages_sent' => Message::withTrashed()->where('sender_id', $user->id)->count(),
                'last_message_at' => $lastMessageAt ? $this->displayTime(Carbon::parse($lastMessageAt), 'd M Y, h:i A') : null,
            ],
            'counts' => [
                'posts' => Post::withModerated()->where('user_id', $user->id)->count(),
                'comments' => Comment::where('user_id', $user->id)->count(),
                'replies' => Reply::where('user_id', $user->id)->count(),
                'likes_given' => PostLike::where('user_id', $user->id)->count(),
                'connections' => Connection::forUser($user->id)->accepted()->count(),
                'pending_sent' => Connection::where('sender_id', $user->id)->pending()->count(),
                'pending_received' => Connection::where('receiver_id', $user->id)->pending()->count(),
                'followers' => UserFollow::where('following_id', $user->id)->count(),
                'following' => UserFollow::where('follower_id', $user->id)->count(),
                'blocked_by_user' => UserBlock::where('blocker_id', $user->id)->count(),
                'blocked_this_user' => UserBlock::where('blocked_id', $user->id)->count(),
                'groups' => GroupUser::where('user_id', $user->id)->count(),
                'company_follows' => IndustryFollow::where('user_id', $user->id)->count(),
                'reports_against' => UserReport::where('reported_user_id', $user->id)->count(),
                'open_reports_against' => UserReport::where('reported_user_id', $user->id)->whereIn('status', $openStatuses)->count(),
                'reports_filed' => UserReport::where('reporter_id', $user->id)->count(),
                'logins' => LoginActivity::where('user_id', $user->id)->count(),
                'security_events' => SecurityAuditLog::where('user_id', $user->id)->count(),
                'subscriptions' => Subscription::where('user_id', $user->id)->count(),
                'transactions' => Transaction::where('user_id', $user->id)->count(),
                'boosts' => AdCampaign::where('user_id', $user->id)->count(),
                'jobs' => IndustryJobPost::where('created_by', $user->id)->count(),
                'job_applications' => IndustryJobApplication::where('applicant_id', $user->id)->count(),
                'products' => IndustryProduct::withTrashed()->where('creator_id', $user->id)->count(),
                'publications' => Publication::withTrashed()->where('creator_id', $user->id)->count(),
            ],
        ];
    }

    /**
     * Toggle or update suspension status of a user.
     */
    public function toggleSuspend(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = User::withTrashed()->findOrFail($id);

        $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $accountModeration = app(AccountModerationService::class);

        if ($user->trashed()) {
            return response()->json([
                'success' => false,
                'message' => 'This account is pending deletion and cannot be suspended or reactivated.',
            ], 422);
        }

        if (! $accountModeration->canBeSuspended($user)) {
            return response()->json([
                'success' => false,
                'message' => 'Admin accounts cannot be suspended.',
            ], 403);
        }

        if ($request->has('is_suspended')) {
            $suspend = filter_var($request->input('is_suspended'), FILTER_VALIDATE_BOOLEAN);
        } elseif ($request->filled('status')) {
            $suspend = $request->input('status') === 'suspended';
        } else {
            $suspend = ! $user->is_suspended;
        }

        $reason = trim((string) $request->input('reason', ''));

        // The member is told why at sign-in and by email, so a suspension always needs a reason.
        if ($suspend && ! $user->is_suspended && mb_strlen($reason) < self::MIN_SUSPENSION_REASON_LENGTH) {
            throw ValidationException::withMessages([
                'reason' => 'Write the reason for this suspension (at least '.self::MIN_SUSPENSION_REASON_LENGTH.' characters). The member is shown it.',
            ]);
        }

        // Records the reason, signs the member out everywhere, audits and emails them.
        $suspend
            ? $accountModeration->suspend($user, $request->user(), $reason, ['source' => 'user_management'])
            : $accountModeration->reactivate($user, $request->user());

        return response()->json([
            'success' => true,
            'message' => $user->is_suspended
                ? 'User has been suspended successfully.'
                : 'User has been unsuspended successfully.',
            'data' => [
                'id' => $user->id,
                'is_suspended' => (bool) $user->is_suspended,
                'status' => $user->is_suspended ? 'suspended' : 'active',
                'suspended_at' => $user->suspended_at?->toIso8601String(),
                'suspension_reason' => $user->suspension_reason,
            ],
        ], 200);
    }

    /**
     * Email someone who signed up but never finished onboarding. At most once a day per person.
     */
    public function sendOnboardingReminder(Request $request, int $id): JsonResponse
    {
        $user = $this->findIncompleteSignup($id);

        if ($user->is_suspended) {
            return response()->json(['success' => false, 'message' => 'This account is suspended.'], 422);
        }

        $key = $this->reminderCacheKey($user->id);
        $sentAt = now()->toIso8601String();

        // Cache::add is atomic, so two quick clicks cannot both send an email.
        if (! Cache::add($key.':cooldown', $sentAt, now()->addHours(self::REMINDER_COOLDOWN_HOURS))) {
            $lastSent = Cache::get($key) ?? Cache::get($key.':cooldown');

            return response()->json([
                'success' => false,
                'message' => 'A reminder was already sent '.Carbon::parse($lastSent)->diffForHumans().'. Try again tomorrow.',
            ], 429);
        }

        try {
            $user->notify(new OnboardingReminderNotification((bool) $user->is_verified));
        } catch (\Throwable $e) {
            Cache::forget($key.':cooldown');
            throw $e;
        }
        Cache::put($key, $sentAt, now()->addDays(30));

        app(SecurityAuditService::class)->log($request->user(), 'admin.user.onboarding_reminder_sent', [
            'target_user_id' => $user->id,
        ], 'info', $request);

        return response()->json([
            'success' => true,
            'message' => 'Reminder sent to '.$user->email.'.',
            'data' => ['id' => $user->id, 'last_reminded_at' => $sentAt],
        ]);
    }

    /**
     * Remove an abandoned or fake sign-up. It never finished onboarding, so there
     * is nothing to keep: the account is closed and anonymised straight away.
     * Members who did finish onboarding are suspended instead, never removed here.
     */
    public function removeIncompleteSignup(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:'.self::MIN_SUSPENSION_REASON_LENGTH, 'max:1000'],
        ]);

        $user = $this->findIncompleteSignup($id);
        $email = $user->email;

        $user->delete();

        try {
            app(AccountPurgeService::class)->purge($user, 'admin_removed_incomplete_signup', $request->user());
        } catch (\Throwable $e) {
            // All or nothing: never leave a closed account that no list shows.
            $user->restore();
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'The sign-up could not be removed. Nothing was changed; please try again.',
            ], 503);
        }

        app(SecurityAuditService::class)->log($request->user(), 'admin.user.incomplete_signup_removed', [
            'target_user_id' => $user->id,
            'reason' => $validated['reason'],
        ], 'warning', $request);

        return response()->json([
            'success' => true,
            'message' => "The sign-up for {$email} was removed.",
        ]);
    }

    private function findIncompleteSignup(int $id): User
    {
        /** @var User $user */
        $user = User::query()->with('profile')->findOrFail($id);

        if ($user->hasRole('admin')) {
            abort(response()->json(['success' => false, 'message' => 'Admin accounts cannot be changed here.'], 403));
        }

        if ($user->profile !== null) {
            abort(response()->json([
                'success' => false,
                'message' => 'This member has finished signing up. Suspend the account instead.',
            ], 422));
        }

        return $user;
    }

    /**
     * Format a timestamp in the viewing admin's time zone (sent by the dashboard as
     * X-Timezone), falling back to the app time zone. Stored times stay UTC.
     */
    private function displayTime(?CarbonInterface $time, string $format = 'd M Y, h:i A'): ?string
    {
        if ($time === null) {
            return null;
        }

        $zone = request()->header('X-Timezone');
        $zone = is_string($zone) && in_array($zone, \DateTimeZone::listIdentifiers(), true)
            ? $zone
            : config('app.timezone');

        return $time->copy()->setTimezone($zone)->format($format);
    }

    private function reminderCacheKey(int $userId): string
    {
        return "admin:onboarding-reminder:{$userId}";
    }

    /**
     * Get deleted account logs (Leave Requests).
     */
    public function getDeletedAccountLogs(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', 'string', Rule::in(['soonest', 'newest', 'oldest'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $search = trim((string) ($validated['search'] ?? ''));

        // Every closed account in its grace period; the request log only adds the reason and dates.
        $graceDays = AccountPurgeService::GRACE_DAYS;
        $query = $this->closedAccountsQuery()
            ->leftJoin('deleted_account_logs as dal', 'dal.user_id', '=', 'users.id')
            ->select([
                'users.id as user_id',
                'users.first_name',
                'users.last_name',
                'users.email',
                'users.deleted_at',
                'dal.id as log_id',
                'dal.user_name',
                'dal.user_email',
                'dal.reason',
                DB::raw('COALESCE(dal.requested_at, users.deleted_at) as requested_at'),
                DB::raw("COALESCE(dal.permanent_delete_at, DATE_ADD(users.deleted_at, INTERVAL {$graceDays} DAY)) as delete_on"),
            ]);
        $this->applySearch($query, $search);

        $overdueCount = (clone $query)->having('delete_on', '<', now()->startOfDay())->get()->count();

        match ($validated['sort'] ?? 'soonest') {
            'newest' => $query->orderByDesc('requested_at')->orderByDesc('users.id'),
            'oldest' => $query->orderBy('requested_at')->orderBy('users.id'),
            default => $query->orderBy('delete_on')->orderBy('users.id'),
        };

        $deletedAccounts = $query->paginate((int) ($validated['per_page'] ?? 20));
        $today = Carbon::now()->startOfDay();

        $data = $deletedAccounts->getCollection()->map(function (User $account, int $index) use ($deletedAccounts, $today): array {
            $requestedAt = Carbon::parse($account->getAttribute('requested_at'));
            $deleteOn = Carbon::parse($account->getAttribute('delete_on'));
            $daysLeft = (int) $today->diffInDays($deleteOn->copy()->startOfDay(), false);
            $name = trim(($account->first_name ?? '').' '.($account->last_name ?? ''));

            return [
                'sl_no' => (($deletedAccounts->currentPage() - 1) * $deletedAccounts->perPage()) + $index + 1,
                'id' => $account->getAttribute('log_id') ?? 'user-'.$account->user_id,
                'user_id' => $account->getAttribute('user_id'),
                'full_name' => $name !== '' ? $name : ($account->getAttribute('user_name') ?: $account->email),
                'email' => $account->email ?? $account->getAttribute('user_email'),
                'reason' => $account->getAttribute('reason'),
                'request_date' => $this->displayTime($requestedAt, 'd M Y'),
                'permanently_delete' => $this->displayTime($deleteOn, 'd M Y'),
                'remaining_days' => max(0, $daysLeft).' Days',
                'days_left' => $daysLeft,
                'requested_at_iso' => $requestedAt->toIso8601String(),
                'permanent_delete_at_iso' => $deleteOn->toIso8601String(),
            ];
        });

        return response()->json([
            'success' => true,
            'total_request' => $this->closedAccountsQuery()->count(),
            'overdue_count' => $overdueCount,
            'data' => $data,

            'pagination' => [
                'current_page' => $deletedAccounts->currentPage(),
                'per_page' => $deletedAccounts->perPage(),
                'total' => $deletedAccounts->total(),
                'last_page' => $deletedAccounts->lastPage(),
                'from' => $deletedAccounts->firstItem(),
                'to' => $deletedAccounts->lastItem(),
            ],
        ]);
    }

    /**
     * Internal helper to retrieve paginated users by tier.
     */
    protected function getUsersByTier(Request $request, string $tier): JsonResponse
    {
        $filters = $this->validatedListFilters($request);
        $perPage = min(max($request->integer('per_page', 15), 1), 100);

        $paginated = $this->filteredUserQuery($tier, $filters)
            ->paginate($perPage)
            ->withQueryString();

        $rows = $paginated->getCollection()->map(function (User $user, int $index) use ($paginated, $tier): array {
            $slNo = (($paginated->currentPage() - 1) * $paginated->perPage()) + $index + 1;

            return $this->formatUserListRow($user, $slNo, $tier);
        });

        return response()->json([
            'success' => true,
            'tier' => $tier,
            'filters' => $filters,
            'summary' => $this->getSummaryMetrics(),
            'total_users' => $paginated->total(),
            'data' => $rows,
            'pagination' => [
                'current_page' => $paginated->currentPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'last_page' => $paginated->lastPage(),
                'from' => $paginated->firstItem(),
                'to' => $paginated->lastItem(),
            ],
        ], 200);
    }

    /**
     * Get aggregate overview statistics and recent onboarded users.
     */
    public function overview(Request $request): JsonResponse
    {
        $summary = $this->getSummaryMetrics();
        $base = $this->buildBaseUserQuery();

        $recentUsers = (clone $base)
            ->with(['profile.state', 'industry', 'subscriptions.plan'])
            ->latest('id')
            ->take(5)
            ->get()
            ->map(fn (User $user, int $i): array => $this->formatUserListRow($user, $i + 1, 'all'));

        return response()->json([
            'success' => true,
            'summary' => $summary,
            'recent_users' => $recentUsers,
        ], 200);
    }

    /**
     * Compute summary metrics for all user tiers.
     */
    public function getSummaryMetrics(): array
    {
        $base = $this->buildBaseUserQuery();

        $totalUsers = (clone $base)->count();

        $proIndustryCount = (clone $base)->where(function (Builder $q): void {
            $q->whereHas('industry')
                ->orWhereHas('subscriptions', function (Builder $sub): void {
                    $sub->whereIn('status', ['active', 'trialing'])
                        ->where(function (Builder $period): void {
                            $period->whereNull('current_period_end')
                                ->orWhere('current_period_end', '>', now());
                        })
                        ->whereHas('plan', fn (Builder $p) => $p->where('plan_type', PlanType::INDUSTRY->value));
                });
        })->count();

        $premiumCount = (clone $base)
            ->whereDoesntHave('industry')
            ->whereDoesntHave('subscriptions', function (Builder $sub): void {
                $sub->whereIn('status', ['active', 'trialing'])
                    ->where(function (Builder $period): void {
                        $period->whereNull('current_period_end')
                            ->orWhere('current_period_end', '>', now());
                    })
                    ->whereHas('plan', fn (Builder $p) => $p->where('plan_type', PlanType::INDUSTRY->value));
            })
            ->whereHas('subscriptions', function (Builder $sub): void {
                $sub->whereIn('status', ['active', 'trialing'])
                    ->where(function (Builder $period): void {
                        $period->whereNull('current_period_end')
                            ->orWhere('current_period_end', '>', now());
                    })
                    ->whereHas('plan', fn (Builder $p) => $p->where('plan_type', PlanType::PREMIUM->value));
            })->count();

        $basicCount = (clone $base)
            ->whereDoesntHave('industry')
            ->whereDoesntHave('subscriptions', function (Builder $sub): void {
                $sub->whereIn('status', ['active', 'trialing'])
                    ->where(function (Builder $period): void {
                        $period->whereNull('current_period_end')
                            ->orWhere('current_period_end', '>', now());
                    });
            })->count();

        $suspendedCount = (clone $base)->where('is_suspended', true)->count();
        $activeCount = (clone $base)->where('is_suspended', false)->count();
        $deletionPendingCount = $this->closedAccountsQuery()->count();
        $pendingLeavesCount = $deletionPendingCount;
        $incompleteCount = $this->buildBaseUserQuery(false)->doesntHave('profile')->count();
        $newThisMonth = (clone $base)->where('created_at', '>=', now()->startOfMonth())->count();

        return [
            'total_users' => $totalUsers,
            'basic_users' => $basicCount,
            'premium_users' => $premiumCount,
            'pro_industry_users' => $proIndustryCount,
            'active_users' => $activeCount,
            'suspended_users' => $suspendedCount,
            'pending_leaves' => $pendingLeavesCount,
            'deletion_pending_users' => $deletionPendingCount,
            'incomplete_users' => $incompleteCount,
            'new_this_month' => $newThisMonth,
        ];
    }

    /**
     * Build base query excluding admins and un-onboarded users (must have user_profile).
     */
    protected function buildBaseUserQuery(?bool $onboarded = true): Builder
    {
        return User::query()
            ->whereDoesntHave('roles', fn (Builder $q) => $q->where('name', 'admin'))
            ->where('email', '!=', 'admin@gmail.com')
            ->when($onboarded === true, fn (Builder $q) => $q->has('profile'))
            ->when($onboarded === false, fn (Builder $q) => $q->doesntHave('profile'));
    }

    /**
     * Closed accounts still in their grace period. The single source for the
     * "Pending deletion" filter, its count and the Deletion requests page.
     */
    private function closedAccountsQuery(): Builder
    {
        return $this->buildBaseUserQuery(null)->onlyTrashed()->whereNull('users.purged_at');
    }

    /**
     * Apply tier scope to query.
     */
    protected function applyTierScope(Builder $query, string $tier): void
    {
        if ($tier === 'pro_industry') {
            $query->where(function (Builder $q): void {
                $q->whereHas('industry')
                    ->orWhereHas('subscriptions', function (Builder $sub): void {
                        $sub->whereIn('status', ['active', 'trialing'])
                            ->where(function (Builder $period): void {
                                $period->whereNull('current_period_end')
                                    ->orWhere('current_period_end', '>', now());
                            })
                            ->whereHas('plan', fn (Builder $p) => $p->where('plan_type', PlanType::INDUSTRY->value));
                    });
            });
        } elseif ($tier === 'premium') {
            $query->whereDoesntHave('industry')
                ->whereDoesntHave('subscriptions', function (Builder $sub): void {
                    $sub->whereIn('status', ['active', 'trialing'])
                        ->where(function (Builder $period): void {
                            $period->whereNull('current_period_end')
                                ->orWhere('current_period_end', '>', now());
                        })
                        ->whereHas('plan', fn (Builder $p) => $p->where('plan_type', PlanType::INDUSTRY->value));
                })
                ->whereHas('subscriptions', function (Builder $sub): void {
                    $sub->whereIn('status', ['active', 'trialing'])
                        ->where(function (Builder $period): void {
                            $period->whereNull('current_period_end')
                                ->orWhere('current_period_end', '>', now());
                        })
                        ->whereHas('plan', fn (Builder $p) => $p->where('plan_type', PlanType::PREMIUM->value));
                });
        } elseif ($tier === 'basic') {
            $query->whereDoesntHave('industry')
                ->whereDoesntHave('subscriptions', function (Builder $sub): void {
                    $sub->whereIn('status', ['active', 'trialing'])
                        ->where(function (Builder $period): void {
                            $period->whereNull('current_period_end')
                                ->orWhere('current_period_end', '>', now());
                        });
                });
        }
    }

    /**
     * Apply search keyword to user query.
     */
    protected function applySearch(Builder $query, ?string $search): void
    {
        $search = $this->escapeLike(trim((string) $search));
        if ($search === '') {
            return;
        }

        $query->where(function (Builder $q) use ($search): void {
            $q->where('first_name', 'like', "%{$search}%")
                ->orWhere('last_name', 'like', "%{$search}%")
                ->orWhere('username', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")
                ->orWhere('mobile', 'like', "%{$search}%")
                ->orWhereRaw("CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, '')) LIKE ?", ["%{$search}%"]);
        });
    }

    /**
     * Apply status filter.
     */
    protected function applyStatusFilter(Builder $query, ?string $status): void
    {
        if (! $status || $status === 'all') {
            return;
        }

        if ($status === 'suspended') {
            $query->where('is_suspended', true);
        } elseif ($status === 'active') {
            $query->where('is_suspended', false);
        } elseif ($status === 'deletion_pending') {
            // Members who asked to delete their account are soft deleted until it is purged.
            $query->onlyTrashed()->whereNull('users.purged_at');
        }
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * Format a user model for table listing.
     */
    protected function formatUserListRow(User $user, int $slNo, string $tier): array
    {
        $state = $user->profile?->state?->name;
        $country = $user->profile?->country;
        $location = trim(implode(', ', array_filter([$state, $country]))) ?: null;

        // Worked out from the eager-loaded subscriptions: no queries per row.
        $liveSubscriptions = $this->liveSubscriptions($user->subscriptions);
        $userTier = $tier !== 'all' ? $tier : $this->tierFromLoaded($user, $liveSubscriptions);

        // Only a plan that grants access right now; a lapsed plan would contradict the tier shown.
        $activeSub = $liveSubscriptions->sortByDesc('id')->first();
        $planData = $activeSub && $activeSub->plan ? [
            'id' => $activeSub->plan->id,
            'name' => $activeSub->plan->name,
            'plan_type' => $activeSub->plan->plan_type instanceof PlanType ? $activeSub->plan->plan_type->value : $activeSub->plan->plan_type,
            'billing_rate' => $activeSub->isComplimentary() ? '0.00' : $activeSub->plan->billing_rate,
            'billing_cycle' => $activeSub->plan->billing_cycle,
            'status' => $activeSub->status,
            'current_period_end' => $activeSub->current_period_end?->toIso8601String(),
            'cancel_at_period_end' => (bool) $activeSub->cancel_at_period_end,
            'subscription_id' => $activeSub->id,
            'is_complimentary' => $activeSub->isComplimentary(),
        ] : null;

        $companyData = $user->industry ? [
            'id' => $user->industry->id,
            'name' => $user->industry->name,
            'slug' => $user->industry->slug,
            'industry' => $user->industry->industry,
            'logo' => $user->industry->logo,
            'website' => $user->industry->website,
            'company_size' => $user->industry->company_size,
        ] : null;

        return [
            'sl_no' => $slNo,
            'id' => $user->id,
            'full_name' => trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->username ?: $user->email),
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'username' => $user->username,
            'email' => $user->email,
            'mobile' => $user->mobile,
            'profile_image_url' => $user->profile_image_url,
            'title' => $user->title,
            'location' => $location,
            'profession' => $user->profile?->profession,
            'status' => $user->trashed() ? 'deletion_pending' : ($user->is_suspended ? 'suspended' : ($user->relationLoaded('profile') && $user->profile === null ? 'incomplete' : 'active')),
            'onboarding_complete' => $user->relationLoaded('profile') ? $user->profile !== null : null,
            'email_verified' => (bool) $user->is_verified,
            'signup_method' => $user->relationLoaded('socialAccounts') && $user->socialAccounts->isNotEmpty()
                ? $user->socialAccounts->pluck('provider')->unique()->implode(', ')
                : 'email',
            'last_reminded_at' => Cache::get($this->reminderCacheKey($user->id)),
            'is_suspended' => (bool) $user->is_suspended,
            'is_deleted' => $user->trashed(),
            'suspended_at' => $this->displayTime($user->suspended_at, 'd M Y, h:i A'),
            'suspension_reason' => $user->suspension_reason,
            'is_verified' => (bool) $user->is_verified,
            'last_active_at' => $user->last_login_at ? Carbon::parse($user->last_login_at)->toIso8601String() : null,
            'open_reports_against' => (int) ($user->open_reports_against_count ?? 0),
            'terms_accepted_at' => $this->displayTime($user->terms_accepted_at, 'd M Y, h:i A'),
            'joined_at' => $this->displayTime($user->created_at, 'd M Y'),
            'created_at' => $user->created_at?->toIso8601String(),
            'tier' => $userTier,
            'plan' => $planData,
            'company' => $companyData,
        ];
    }

    /**
     * Subscriptions that currently grant access, using the same rule as the tier filters.
     *
     * @param  Collection<int, Subscription>  $subscriptions
     * @return Collection<int, Subscription>
     */
    private function liveSubscriptions(Collection $subscriptions): Collection
    {
        return $subscriptions->filter(fn (Subscription $sub): bool => $sub->grantsAccess());
    }

    /**
     * @param  Collection<int, Subscription>  $liveSubscriptions
     */
    private function tierFromLoaded(User $user, Collection $liveSubscriptions): string
    {
        $hasPlan = fn (PlanType $type): bool => $liveSubscriptions->contains(function (Subscription $sub) use ($type): bool {
            $planType = $sub->plan?->plan_type;

            return ($planType instanceof PlanType ? $planType->value : $planType) === $type->value;
        });

        if ($user->industry !== null || $hasPlan(PlanType::INDUSTRY)) {
            return 'pro_industry';
        }

        return $hasPlan(PlanType::PREMIUM) ? 'premium' : 'basic';
    }
}
