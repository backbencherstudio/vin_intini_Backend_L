<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\GroupInvitation;
use App\Models\GroupUser;
use App\Models\Post;
use App\Models\Scopes\VisiblePostScope;
use App\Models\User;
use App\Models\UserReport;
use App\Services\Safety\GroupModerationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin oversight of member-created groups: find them, inspect their
 * members and activity, and suspend or restore them.
 */
class GroupManagementController extends Controller
{
    public const STATUSES = ['all', 'active', 'suspended', 'reported'];

    public const SORTS = ['newest', 'oldest', 'members', 'reports'];

    public function __construct(
        protected GroupModerationService $groupModeration,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', Rule::in(self::STATUSES)],
            'type' => ['nullable', 'string', Rule::in(['all', 'public', 'private'])],
            'sort' => ['nullable', 'string', Rule::in(self::SORTS)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $search = trim((string) ($validated['search'] ?? ''));
        $status = $validated['status'] ?? 'all';
        $type = $validated['type'] ?? 'all';
        $sort = $validated['sort'] ?? 'newest';

        $query = $this->withListCounts(Group::query()->with(['creator' => fn ($q) => $q->withTrashed()]));

        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            $query->where(function (Builder $q) use ($escaped, $search): void {
                $q->where('groups.name', 'like', "%{$escaped}%")
                    ->orWhere('groups.slug', 'like', "%{$escaped}%")
                    ->orWhereHas('creator', function (Builder $u) use ($escaped): void {
                        $u->where('first_name', 'like', "%{$escaped}%")
                            ->orWhere('last_name', 'like', "%{$escaped}%")
                            ->orWhere('email', 'like', "%{$escaped}%")
                            ->orWhere('username', 'like', "%{$escaped}%");
                    });

                if (ctype_digit($search)) {
                    $q->orWhere('groups.id', (int) $search);
                }
            });
        }

        match ($status) {
            'active' => $query->whereNull('groups.suspended_at'),
            'suspended' => $query->whereNotNull('groups.suspended_at'),
            'reported' => $query->whereHas('reports', fn (Builder $r) => $r->whereIn('status', UserReport::OPEN_STATUSES)),
            default => null,
        };

        if ($type !== 'all') {
            $query->where('groups.type', $type);
        }

        match ($sort) {
            'oldest' => $query->oldest('groups.id'),
            'members' => $query->orderByDesc('members_count')->latest('groups.id'),
            'reports' => $query->orderByDesc('open_reports_count')->orderByDesc('reports_count')->latest('groups.id'),
            default => $query->latest('groups.id'),
        };

        $groups = $query->paginate((int) ($validated['per_page'] ?? 20))->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Groups retrieved successfully.',
            'summary' => [
                'total_groups' => Group::count(),
                'public_groups' => Group::where('type', 'public')->count(),
                'private_groups' => Group::where('type', 'private')->count(),
                'suspended_groups' => Group::whereNotNull('suspended_at')->count(),
                'reported_groups' => Group::whereHas('reports', fn (Builder $r) => $r->whereIn('status', UserReport::OPEN_STATUSES))->count(),
                'new_this_month' => Group::where('created_at', '>=', now()->startOfMonth())->count(),
            ],
            'data' => $groups->getCollection()->map(fn (Group $group): array => $this->formatRow($group))->values(),
            'pagination' => [
                'current_page' => $groups->currentPage(),
                'per_page' => $groups->perPage(),
                'total' => $groups->total(),
                'last_page' => $groups->lastPage(),
                'from' => $groups->firstItem(),
                'to' => $groups->lastItem(),
            ],
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $group = $this->withListCounts(Group::query()->with([
            'creator' => fn ($q) => $q->withTrashed(),
            'suspendedBy' => fn ($q) => $q->withTrashed(),
        ]))->findOrFail($id);

        $memberStatusCounts = GroupUser::where('group_id', $group->id)
            ->selectRaw('status, COUNT(*) as aggregate_count')
            ->groupBy('status')
            ->pluck('aggregate_count', 'status');

        $groupPosts = fn (): Builder => Post::withModerated()
            ->whereHas('groups', fn (Builder $q) => $q->where('groups.id', $group->id));

        $admins = $group->members()
            ->withTrashed()
            ->wherePivot('role', 'admin')
            ->limit(10)
            ->get(['users.id', 'first_name', 'last_name', 'username', 'email', 'profile_image']);

        return response()->json([
            'success' => true,
            'message' => 'Group retrieved successfully.',
            'data' => [
                ...$this->formatRow($group),
                'description' => $group->description,
                'rules' => $group->rules,
                'location' => $group->location,
                'industry' => array_values(array_filter((array) ($group->industry ?? []))),
                'cover_photo_url' => $group->cover_photo_url,
                'allow_member_invites' => (bool) $group->allow_member_invites,
                'require_post_approval' => (bool) $group->require_post_approval,
                'suspended_by' => $group->suspendedBy ? $this->formatPerson($group->suspendedBy) : null,
                'counts' => [
                    'active_members' => (int) ($memberStatusCounts['active'] ?? 0),
                    'banned_members' => (int) ($memberStatusCounts['banned'] ?? 0),
                    'pending_invitations' => GroupInvitation::where('group_id', $group->id)->count(),
                    'posts' => $groupPosts()->count(),
                    'hidden_posts' => $groupPosts()->whereNotNull('posts.hidden_at')->count(),
                    'posts_last_30_days' => $groupPosts()->where('posts.created_at', '>=', now()->subDays(30))->count(),
                    'reports' => (int) $group->reports_count,
                    'open_reports' => (int) $group->open_reports_count,
                ],
                'admins' => $admins->map(fn (User $user): array => $this->formatPerson($user))->values(),
            ],
        ]);
    }

    public function members(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', Rule::in(['all', 'active', 'banned'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $group = Group::findOrFail($id);
        $search = trim((string) ($validated['search'] ?? ''));
        $status = $validated['status'] ?? 'all';

        $members = $group->members()
            ->withTrashed()
            ->when($status !== 'all', fn ($q) => $q->where('group_users.status', $status))
            ->when($search !== '', function ($q) use ($search): void {
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
                $q->where(function ($u) use ($escaped): void {
                    $u->where('first_name', 'like', "%{$escaped}%")
                        ->orWhere('last_name', 'like', "%{$escaped}%")
                        ->orWhere('email', 'like', "%{$escaped}%")
                        ->orWhere('username', 'like', "%{$escaped}%");
                });
            })
            ->withPivot(['status', 'created_at'])
            ->orderByRaw("CASE WHEN group_users.role = 'admin' THEN 0 ELSE 1 END")
            ->orderByDesc('group_users.created_at')
            ->paginate((int) ($validated['per_page'] ?? 15), ['users.id', 'first_name', 'last_name', 'username', 'email', 'profile_image', 'is_suspended', 'users.deleted_at']);

        return response()->json([
            'success' => true,
            'message' => 'Group members retrieved successfully.',
            'data' => $members->getCollection()->map(fn (User $user): array => [
                ...$this->formatPerson($user),
                'role' => $user->pivot->role ?? 'member',
                'status' => $user->pivot->status ?? 'active',
                'is_creator' => (int) $user->id === (int) $group->creator_id,
                'is_suspended' => (bool) $user->is_suspended,
                'is_deleted' => $user->trashed(),
                'joined_at' => $user->pivot->created_at?->toIso8601String(),
                'joined_at_formatted' => $user->pivot->created_at?->format('M d, Y'),
            ])->values(),
            'pagination' => [
                'current_page' => $members->currentPage(),
                'per_page' => $members->perPage(),
                'total' => $members->total(),
                'last_page' => $members->lastPage(),
            ],
        ]);
    }

    public function suspend(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ], [
            'reason.required' => 'Tell the group creator why the group is being suspended.',
            'reason.min' => 'Give the group creator a clear reason (at least 5 characters).',
        ]);

        $group = Group::findOrFail($id);

        if (! $this->groupModeration->suspend($group, $request->user(), $validated['reason'])) {
            return response()->json([
                'success' => false,
                'message' => 'This group is already suspended.',
            ], 422);
        }

        return $this->stateResponse($group, 'Group suspended. It is hidden from members and the creator has been notified.');
    }

    public function restore(Request $request, int $id): JsonResponse
    {
        $group = Group::findOrFail($id);

        if (! $this->groupModeration->restore($group, $request->user())) {
            return response()->json([
                'success' => false,
                'message' => 'This group is not suspended.',
            ], 422);
        }

        return $this->stateResponse($group, 'Group restored. It is visible to members again and the creator has been notified.');
    }

    private function stateResponse(Group $group, string $message): JsonResponse
    {
        $group = $this->withListCounts(Group::query()->with(['creator' => fn ($q) => $q->withTrashed()]))->findOrFail($group->id);

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $this->formatRow($group),
        ]);
    }

    /**
     * @param  Builder<Group>  $query
     * @return Builder<Group>
     */
    private function withListCounts(Builder $query): Builder
    {
        return $query->withCount([
            'members' => fn (Builder $q) => $q->where('group_users.status', 'active'),
            // Count every post, including those hidden by moderation or by this suspension.
            'posts' => fn (Builder $q) => $q->withoutGlobalScope(VisiblePostScope::class),
            'reports',
            'reports as open_reports_count' => fn (Builder $q) => $q->whereIn('status', UserReport::OPEN_STATUSES),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatRow(Group $group): array
    {
        return [
            'id' => $group->id,
            'name' => $group->name,
            'slug' => $group->slug,
            'logo_url' => $group->logo_url,
            'type' => $group->type,
            'discoverability' => $group->discoverability,
            'members_count' => (int) ($group->members_count ?? 0),
            'posts_count' => (int) ($group->posts_count ?? 0),
            'reports_count' => (int) ($group->reports_count ?? 0),
            'open_reports_count' => (int) ($group->open_reports_count ?? 0),
            'creator' => $group->creator ? $this->formatPerson($group->creator) : null,
            'is_suspended' => $group->isSuspended(),
            'suspended_at' => $group->suspended_at?->toIso8601String(),
            'suspended_at_formatted' => $group->suspended_at?->format('M d, Y h:i A'),
            'suspension_reason' => $group->suspension_reason,
            'public_url' => '/mu/my-network/group/'.($group->slug ?: $group->id),
            'created_at' => $group->created_at?->toIso8601String(),
            'created_at_formatted' => $group->created_at?->format('M d, Y'),
        ];
    }

    /**
     * @return array{id: int, name: string, username: string|null, email: string|null, profile_image_url: string|null, is_deleted: bool}
     */
    private function formatPerson(User $user): array
    {
        return [
            'id' => (int) $user->id,
            'name' => trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: ($user->username ?? 'Member'),
            'username' => $user->username,
            'email' => $user->email,
            'profile_image_url' => $user->profile_image_url,
            'is_deleted' => $user->trashed(),
        ];
    }
}
