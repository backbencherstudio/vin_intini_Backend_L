<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Connection;
use App\Models\Group;
use App\Models\GroupInvitation;
use App\Models\GroupUser;
use App\Models\User;
use App\Notifications\GroupInvitationAcceptedNotification;
use App\Notifications\GroupInvitationNotification;
use App\Services\Group\GroupMembershipService;
use App\Services\Media\OptimizedImageUploadService;
use App\Services\Media\ProfileImageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class GroupController extends Controller
{
    public function __construct(
        protected GroupMembershipService $membershipService
    ) {}

    public function groupSuggestions(Request $request)
    {
        $user = $request->user();
        $limit = max(1, min((int) $request->integer('limit', 10), 50));

        $groups = Group::query()
            ->notSuspended()
            ->where('type', 'public')
            ->where('discoverability', 'listed')
            ->whereHas('creator', fn ($query) => $query->visibleToMembers())
            ->whereDoesntHave('members', function ($query) use ($user): void {
                $query->where('users.id', $user->id);
            })
            ->withCount([
                'members as total_member',
            ])
            ->inRandomOrder()
            ->limit($limit)
            ->get([
                'id',
                'name',
                'logo',
            ]);

        $groups = $groups->map(fn (Group $group): array => [
            'id' => $group->id,
            'name' => $group->name,
            'logo_url' => $group->logo_url,
            'total_member' => (int) $group->total_member,
        ])->values();

        if ($groups->isEmpty()) {
            return response()->json([
                'success' => true,
                'message' => 'No group suggestions available at the moment. Please check back later.',
                'status' => 'success',
                'data' => [],
                'stats' => [
                    'total_groups' => 0,
                ],
                'total' => 0,
                'limit' => $limit,
                'current_page' => 1,
                'total_page' => 0,
                'last_page' => 0,
                'filters' => [],
            ], 200);
        }

        return response()->json([
            'success' => true,
            'message' => 'Group suggestions retrieved successfully.',
            'status' => 'success',
            'data' => $groups,
            'stats' => [
                'total_groups' => $groups->count(),
            ],
            'total' => $groups->count(),
            'limit' => $limit,
            'current_page' => 1,
            'total_page' => 1,
            'last_page' => 1,
            'filters' => [],
        ], 200);
    }

    public function store(Request $request, OptimizedImageUploadService $imageUploadService)
    {
        $data = $request->all();

        if (isset($data['industry']) && is_string($data['industry'])) {
            $data['industry'] = array_map(trim(...), explode(',', $data['industry']));
        }

        $request->merge($data);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            // 'name' => 'required|string|max:255|unique:groups,name',
            'description' => 'required|string|max:2500',
            'industry' => 'required|array|max:3',
            'location' => 'nullable|string|max:255',
            'rules' => 'nullable|string|max:2500',
            'type' => 'required|in:public,private',
            'discoverability' => 'required|in:listed,unlisted',
            'allow_member_invites' => 'boolean',
            'require_post_approval' => 'boolean',
            'logo' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
            'cover_photo' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:5120',
        ]);

        // --- unique slug generation ---
        $baseSlug = Str::slug($validated['name']);
        $finalSlug = $baseSlug;
        $counter = 1;

        while (Group::where('slug', $finalSlug)->exists()) {
            $finalSlug = $baseSlug.'-'.$counter;
            $counter++;
        }
        $validated['slug'] = $finalSlug;
        // ---------------------------------------------------

        if ($request->hasFile('logo')) {
            $validated['logo'] = $imageUploadService->store($request->file('logo'), 'group_logos');
        }

        if ($request->hasFile('cover_photo')) {
            $validated['cover_photo'] = $imageUploadService->store($request->file('cover_photo'), 'group_covers');
        }

        $validated['creator_id'] = auth()->id();

        $group = Group::create($validated);

        $group->members()->attach(auth()->id(), ['role' => 'admin']);

        return response()->json([
            'status' => 'success',
            'message' => 'Group created successfully!',
            'data' => $group->load(['creator:id,username,first_name,last_name,email,profile_image']),
        ], 201);
    }

    public function show(Request $request, $id)
    {
        $group = Group::with(['creator:id,first_name,last_name,title,profile_image,is_suspended,deleted_at'])
            ->withCount(['members' => function ($query): void {
                $query->where('group_users.status', 'active');
            }])
            ->byIdentifier($id)
            ->first();

        $user = $request->user();

        // Suspended groups are gone for everyone except the creator, who sees why.
        if (! $group || ! $group->isAvailableTo($user)) {
            return response()->json(['status' => 'error', 'message' => 'Group not found'], 404);
        }

        // The group stays for its members, but a suspended or closed creator is not shown to them.
        if ($group->creator?->isShieldedFrom($user)) {
            $group->setRelation('creator', null);
        }

        $isMember = false;
        $notificationStatus = null;
        $mutualMembers = [];
        $mutualMembersCount = 0;

        $isEditable = $user && $group->creator_id === $user->id;
        $isAdmin = $isEditable;

        if ($user) {
            $membership = GroupUser::where('group_id', $group->id)
                ->where('user_id', $user->id)
                ->first();

            if ($membership) {
                if ($membership->status === 'banned') {
                    return response()->json(['status' => 'error', 'message' => 'You are banned.', 'is_banned' => true], 403);
                }
                $isMember = true;
                $notificationStatus = $membership->notification_status;

                if ($membership->role === 'admin') {
                    $isAdmin = true;
                }
            }

            $myFriendIds = $this->connectedUserIds($user->id);
            if ($myFriendIds->isNotEmpty()) {
                $mutualQuery = $group->members()
                    ->wherePivot('status', 'active')
                    ->whereNull('users.deleted_at')
                    ->where('users.is_suspended', false)
                    ->whereIn('users.id', $myFriendIds)
                    ->select('users.id', 'username', 'first_name', 'last_name', 'profile_image');

                $mutualMembersCount = $mutualQuery->count();
                $mutualMembers = $mutualQuery->limit(5)->get()->map(fn ($member): array => [
                    'id' => $member->id,
                    'username' => $member->username,
                    'first_name' => $member->first_name,
                    'last_name' => $member->last_name,
                    'profile_image_url' => $member->profile_image_url,
                    'has_verified_badge' => (bool) $member?->has_verified_badge,
                ]);
            }
        }

        if ($group->type === 'private' && ! $isMember && ! $isAdmin) {
            return response()->json([
                'status' => 'success',
                'message' => 'This is a private group. You must be a member to see full details.',
                'data' => [
                    'group' => [
                        'id' => $group->id,
                        'name' => $group->name,
                        'slug' => $group->slug,
                        'description' => $group->description,
                        'rules' => $group->rules,
                        'location' => $group->location,
                        'created_at' => $group->created_at,
                        'logo' => $group->logo,
                        'logo_url' => $group->logo_url,
                        'cover_photo' => $group->cover_photo,
                        'cover_photo_url' => $group->cover_photo_url,
                        'industry' => $group->industry,
                        'type' => $group->type,
                        'members_count' => $group->members_count,
                        'creator' => $group->creator ? [
                            'id' => $group->creator->id,
                            'first_name' => $group->creator->first_name,
                            'last_name' => $group->creator->last_name,
                            'title' => $group->creator->title,
                            'profile_image_url' => $group->creator->profile_image_url,
                            'has_verified_badge' => (bool) $group->creator?->has_verified_badge,
                        ] : null,
                    ],
                    'is_current_user_member' => false,
                    'is_current_user_admin' => $isAdmin,
                    'is_current_user_editable' => $isEditable,
                    'notification_status' => null,
                    'mutual_members_count' => $mutualMembersCount,
                    'mutual_members' => $mutualMembers,
                ],
            ], 200);
        }

        return response()->json([
            'status' => 'success',
            'data' => [
                'group' => $group,
                'is_current_user_member' => $isMember,
                'is_current_user_admin' => $isAdmin,
                'is_current_user_editable' => $isEditable,
                'notification_status' => $notificationStatus,
                'mutual_members_count' => $mutualMembersCount,
                'mutual_members' => $mutualMembers,
                'moderation' => $this->moderationState($group),
            ],
        ], 200);
    }

    public function inviteableUsers(Request $request, $id)
    {
        $group = Group::query()
            ->withCount('members')
            ->find($id);

        if (! $group) {
            return response()->json([
                'status' => 'error',
                'message' => 'Group not found',
            ], 404);
        }

        $currentUser = $request->user();

        if ($group->isSuspended()) {
            return $this->suspendedResponse();
        }

        if (! $this->canInviteToGroup($group, $currentUser->id)) {
            return response()->json([
                'status' => 'error',
                'message' => 'You are not allowed to invite users to this group.',
            ], 403);
        }

        $inviteableUserIds = $this->connectedUserIds($currentUser->id)
            ->diff($group->members()->pluck('users.id')->map(fn ($userId): int => (int) $userId))
            ->diff($this->pendingInvitationUserIds($group->id))
            ->values();

        $perPage = max(1, min((int) $request->integer('per_page', 15), 50));
        $search = trim((string) $request->query('search', ''));

        $query = User::query()
            ->excludeAdmins()
            ->whereIn('id', $inviteableUserIds)
            ->whereNull('deleted_at')
            ->visibleToMembers()
            ->select(['id', 'username', 'first_name', 'last_name', 'title', 'profile_image'])
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($subQuery) use ($search): void {
                    $subQuery
                        ->where('first_name', 'like', '%'.$search.'%')
                        ->orWhere('last_name', 'like', '%'.$search.'%')
                        ->orWhere('title', 'like', '%'.$search.'%')
                        ->orWhere('username', 'like', '%'.$search.'%');
                });
            })
            ->orderBy('first_name')
            ->orderBy('last_name');

        $users = $query->paginate($perPage);

        $data = $users->getCollection()->map(fn (User $user): array => [
            'id' => $user->id,
            'username' => $user->username,
            'first_name' => $user->first_name,
            'last_name' => $user->last_name,
            'title' => $user->title,
            'profile_image_url' => $user->profile_image_url,
            'has_verified_badge' => (bool) $user?->has_verified_badge,
        ])->values();

        return response()->json([
            'success' => true,
            'message' => 'Inviteable users retrieved successfully.',
            'status' => 'success',
            'data' => $data,
            'stats' => [
                'total_users' => $users->total(),
            ],
            'total' => $users->total(),
            'limit' => $users->perPage(),
            'current_page' => $users->currentPage(),
            'total_page' => $users->lastPage(),
            'last_page' => $users->lastPage(),
            'filters' => [
                'group_id' => $group->id,
                'search' => $search !== '' ? $search : null,
            ],
        ], 200);
    }

    public function sendInvitation(Request $request, $id)
    {
        $group = Group::query()
            ->withCount('members')
            ->find($id);

        if (! $group) {
            return response()->json([
                'status' => 'error',
                'message' => 'Group not found',
            ], 404);
        }

        if ($group->isSuspended()) {
            return $this->suspendedResponse();
        }

        if (! $this->membershipService->canInviteToGroup($group, $request->user()->id)) {
            return response()->json([
                'status' => 'error',
                'message' => 'You are not allowed to invite users to this group.',
            ], 403);
        }

        $userIds = $request->input('user_ids');
        if ($userIds !== null) {
            $request->validate([
                'user_ids' => ['required', 'array', 'min:1'],
                'user_ids.*' => ['integer', 'exists:users,id'],
            ]);
            $requestedUserIds = collect($userIds)->map(fn ($id): int => (int) $id)->unique()->values()->all();
        } else {
            $validated = $request->validate([
                'user_id' => ['required', 'integer', 'exists:users,id'],
            ]);
            $requestedUserIds = [(int) $validated['user_id']];
        }

        $result = $this->membershipService->sendInvitations($request->user(), $group, $requestedUserIds);

        if (! $result['success']) {
            $msg = count($requestedUserIds) === 1
                ? 'This user is not eligible for invitation.'
                : 'Some selected users are not eligible for invitation.';

            return response()->json([
                'status' => 'error',
                'message' => $msg,
                'data' => [
                    'invalid_user_ids' => $result['invalid_user_ids'] ?? [],
                ],
            ], 422);
        }

        if ($userIds === null) {
            return response()->json([
                'success' => true,
                'message' => 'Group invitation sent successfully.',
                'status' => 'success',
                'data' => [
                    'group' => [
                        'id' => $group->id,
                        'name' => $group->name,
                        'slug' => $group->slug,
                    ],
                    'invited_user' => $result['invited_users'][0] ?? null,
                ],
            ], 200);
        }

        return response()->json([
            'success' => true,
            'message' => 'Group invitations sent successfully.',
            'status' => 'success',
            'data' => [
                'group' => [
                    'id' => $group->id,
                    'name' => $group->name,
                    'slug' => $group->slug,
                ],
                'invited_users' => $result['invited_users'] ?? [],
            ],
        ], 200);
    }

    public function update(Request $request, $id, OptimizedImageUploadService $imageUploadService)
    {
        $group = Group::findByIdentifierOrFail($id);

        if ($group->creator_id !== auth()->id()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized! You can only edit your own groups.',
            ], 403);
        }

        if ($group->isSuspended()) {
            return $this->lockedWhileSuspendedResponse();
        }

        $input = $request->all();
        if (isset($input['industry']) && is_string($input['industry']) && ! empty($input['industry'])) {
            $input['industry'] = array_map(trim(...), explode(',', $input['industry']));
        }
        $request->merge($input);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('groups', 'name')->ignore($group->id)],
            'description' => 'sometimes|required|string|max:2500',
            'industry' => 'nullable|array|max:3',
            'location' => 'nullable|string|max:255',
            'rules' => 'nullable|string|max:2500',
            'type' => 'sometimes|required|in:public,private',
            'discoverability' => 'sometimes|required|in:listed,unlisted',
            'allow_member_invites' => 'nullable',
            'require_post_approval' => 'nullable',
            'logo' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
            'cover_photo' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:5120',
        ]);

        if ($request->hasFile('logo')) {
            if ($group->logo && Storage::disk('public')->exists($group->logo)) {
                Storage::disk('public')->delete($group->logo);
            }
            $validated['logo'] = $imageUploadService->store($request->file('logo'), 'group_logos');
        }

        if ($request->hasFile('cover_photo')) {
            if ($group->cover_photo && Storage::disk('public')->exists($group->cover_photo)) {
                Storage::disk('public')->delete($group->cover_photo);
            }
            $validated['cover_photo'] = $imageUploadService->store($request->file('cover_photo'), 'group_covers');
        }

        if ($request->has('allow_member_invites')) {
            $validated['allow_member_invites'] = filter_var($request->allow_member_invites, FILTER_VALIDATE_BOOLEAN);
        }
        if ($request->has('require_post_approval')) {
            $validated['require_post_approval'] = filter_var($request->require_post_approval, FILTER_VALIDATE_BOOLEAN);
        }

        $group->update($validated);

        return response()->json([
            'status' => 'success',
            'message' => 'Group updated successfully!',
            'data' => $group->fresh(),
        ], 200);
    }

    public function updateImages(Request $request, ProfileImageService $profileImageService, $id)
    {
        $request->validate([
            'logo' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:5120',
            'cover_photo' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:5120',
        ]);

        if (! $request->hasFile('logo') && ! $request->hasFile('cover_photo')) {
            return response()->json([
                'status' => 'error',
                'message' => 'At least one image file is required.',
                'errors' => [
                    'images' => ['Please provide logo or cover_photo.'],
                ],
            ], 422);
        }

        $group = Group::findByIdentifierOrFail($id);

        if ($group->creator_id !== auth()->id()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Unauthorized! You can only edit your own groups.',
            ], 403);
        }

        if ($group->isSuspended()) {
            return $this->lockedWhileSuspendedResponse();
        }

        $updateData = [];

        if ($request->hasFile('logo')) {
            $updateData['logo'] = $profileImageService->storeUploaded(
                $request->file('logo'),
                $group->logo,
                'group_logos',
            );
        }

        if ($request->hasFile('cover_photo')) {
            $updateData['cover_photo'] = $profileImageService->storeUploaded(
                $request->file('cover_photo'),
                $group->cover_photo,
                'group_covers',
            );
        }

        if ($updateData !== []) {
            $group->update($updateData);
        }

        $group = $group->fresh();

        return response()->json([
            'status' => 'success',
            'message' => 'Group images updated successfully!',
            'data' => [
                'logo' => $group->logo,
                'logo_url' => $group->logo_url,
                'cover_photo' => $group->cover_photo,
                'cover_photo_url' => $group->cover_photo_url,
            ],
        ], 200);
    }

    public function myCreatedGroups(Request $request)
    {
        $userId = auth()->id();

        $limit = max(1, min((int) ($request->input('limit') ?? $request->input('per_page') ?? 10), 100));
        $search = trim((string) $request->query('search', ''));

        $totalCreatedEver = Group::where('creator_id', $userId)->count();

        $query = Group::where('creator_id', $userId)->withCount('members');

        if ($search !== '') {
            $query->where('name', 'LIKE', "%{$search}%");
        }

        $filteredTotal = $search !== '' ? (clone $query)->count() : $totalCreatedEver;
        $totalPages = $filteredTotal > 0 ? (int) ceil($filteredTotal / $limit) : 0;

        $groups = $query
            ->orderByDesc('groups.created_at')
            ->orderByDesc('groups.id')
            ->cursorPaginate(perPage: $limit, cursor: $request->input('cursor'));

        if ($groups->isEmpty()) {
            return response()->json([
                'success' => true,
                'message' => $search !== '' ? 'No groups found matching your search.' : 'You haven’t created any groups yet.',
                'status' => 'success',
                'total_created_groups_count' => $totalCreatedEver,
                'data' => [],
                'stats' => [
                    'total_created_groups_count' => $totalCreatedEver,
                ],
                'total' => $filteredTotal,
                'limit' => $limit,
                'current_page' => 1,
                'total_page' => $totalPages,
                'last_page' => $totalPages,
                'pagination' => $this->cursorPaginationMeta($groups, $filteredTotal),
                'filters' => [
                    'search' => $search !== '' ? $search : null,
                ],
            ], 200);
        }

        $data = $groups->getCollection()->values();

        return response()->json([
            'success' => true,
            'message' => 'Created groups retrieved successfully.',
            'status' => 'success',
            'total_created_groups_count' => $totalCreatedEver,
            'data' => $data,
            'stats' => [
                'total_created_groups_count' => $totalCreatedEver,
            ],
            'total' => $filteredTotal,
            'limit' => $groups->perPage(),
            'current_page' => 1,
            'total_page' => $totalPages,
            'last_page' => $totalPages,
            'pagination' => $this->cursorPaginationMeta($groups, $filteredTotal),
            'filters' => [
                'search' => $search !== '' ? $search : null,
            ],
        ], 200);
    }

    public function myJoinedGroups(Request $request)
    {
        $user = auth('api')->user();

        $limit = max(1, min((int) ($request->input('limit') ?? $request->input('per_page') ?? 10), 100));
        $search = trim((string) $request->query('search', ''));

        $baseQuery = $user->groups()
            ->wherePivot('status', 'active')
            ->whereNull('groups.suspended_at')
            ->whereHas('creator', fn ($q) => $q->whereNull('deleted_at'))
            ->where('groups.creator_id', '!=', $user->id);

        $totalJoinedEver = (clone $baseQuery)->count();

        $query = $baseQuery
            ->with(['creator:id,username,first_name,last_name,email,profile_image'])
            ->withCount(['members' => function ($query): void {
                $query->where('group_users.status', 'active');
            }]);

        if ($search !== '') {
            $query->where('name', 'LIKE', "%{$search}%");
        }

        $filteredTotal = $search !== '' ? (clone $query)->count() : $totalJoinedEver;
        $totalPages = $filteredTotal > 0 ? (int) ceil($filteredTotal / $limit) : 0;

        $groups = $query
            ->orderByDesc('groups.created_at')
            ->orderByDesc('groups.id')
            ->cursorPaginate(perPage: $limit, cursor: $request->input('cursor'));

        if ($groups->isEmpty()) {
            return response()->json([
                'success' => true,
                'message' => $search !== '' ? 'No groups match your search.' : 'You haven’t joined any groups yet.',
                'status' => 'success',
                'total_joined_count' => $totalJoinedEver,
                'data' => [],
                'stats' => [
                    'total_joined_count' => $totalJoinedEver,
                ],
                'total' => $filteredTotal,
                'limit' => $limit,
                'current_page' => 1,
                'total_page' => $totalPages,
                'last_page' => $totalPages,
                'pagination' => $this->cursorPaginationMeta($groups, $filteredTotal),
                'filters' => [
                    'search' => $search !== '' ? $search : null,
                ],
            ], 200);
        }

        $data = $groups->getCollection()->values();

        return response()->json([
            'success' => true,
            'message' => 'Joined groups retrieved successfully.',
            'status' => 'success',
            'total_joined_count' => $totalJoinedEver,
            'data' => $data,
            'stats' => [
                'total_joined_count' => $totalJoinedEver,
            ],
            'total' => $filteredTotal,
            'limit' => $groups->perPage(),
            'current_page' => 1,
            'total_page' => $totalPages,
            'last_page' => $totalPages,
            'pagination' => $this->cursorPaginationMeta($groups, $filteredTotal),
            'filters' => [
                'search' => $search !== '' ? $search : null,
            ],
        ], 200);
    }

    public function joinGroup(Request $request, $group_id = null)
    {
        $targetGroupId = $group_id ?? $request->group_id;

        if (! $targetGroupId) {
            return response()->json(['status' => 'error', 'message' => 'Group ID is required'], 422);
        }

        $group = Group::findByIdentifierOrFail($targetGroupId);

        if ($group->isSuspended()) {
            return response()->json(['status' => 'error', 'message' => 'Group not found'], 404);
        }

        $user = $request->user() ?? auth()->user();
        $userId = auth()->id();

        $existingMembership = $group->members()->where('user_id', $userId)->first();

        if ($existingMembership) {
            if ($existingMembership->pivot->status === 'banned') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'You are banned from this group and cannot re-join.',
                ], 403);
            }

            return response()->json([
                'status' => 'error',
                'message' => 'You are already a member of this group',
            ], 400);
        }

        if ($group->type === 'private') {
            $hasInvitation = GroupInvitation::where('group_id', $group->id)
                ->where('invited_user_id', $userId)
                ->exists();

            if (! $hasInvitation) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'This is a private group. You can only join via invitation.',
                ], 403);
            }
        }

        $group->members()->attach($userId, [
            'role' => 'member',
            'status' => 'active',
        ]);

        $existingInvitation = GroupInvitation::with('inviter')
            ->where('group_id', $group->id)
            ->where('invited_user_id', $userId)
            ->first();

        if ($existingInvitation) {
            $inviter = $existingInvitation->inviter;
            $existingInvitation->delete();

            if ($inviter && (int) $inviter->id !== (int) $user->id) {
                $inviter->notify(new GroupInvitationAcceptedNotification($group, $user, $inviter));
            }
        }

        $this->deleteGroupInvitationNotification($user, $group->id);

        return response()->json([
            'status' => 'success',
            'message' => 'Joined successfully!',
            'group_name' => $group->name,
        ], 200);
    }

    public function leaveGroup(Request $request)
    {
        $request->validate([
            'group_id' => 'required|exists:groups,id',
        ]);

        $group = Group::findOrFail($request->group_id);

        $isMember = $group->members()->where('user_id', auth()->id())->exists();

        if (! $isMember) {
            return response()->json([
                'status' => 'error',
                'message' => 'You are not a member of this group',
            ], 400);
        }

        if ($group->creator_id === auth()->id()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Creator cannot leave the group. You must delete the group or transfer ownership.',
            ], 403);
        }

        // A ban is kept: leaving would delete it and let the member join again.
        $isBanned = $group->users()->where('users.id', auth()->id())->wherePivot('status', 'banned')->exists();
        if ($isBanned) {
            return response()->json([
                'status' => 'error',
                'message' => 'You have been removed from this group.',
            ], 403);
        }

        $group->members()->detach(auth()->id());

        return response()->json([
            'status' => 'success',
            'message' => 'Successfully left the group',
        ], 200);
    }

    public function acceptInvitation(Request $request, int $invitationId)
    {
        $result = $this->membershipService->acceptInvitation($request->user(), $invitationId);

        if (! $result) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invitation not found.',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Invitation accepted successfully.',
            'data' => [
                'group_id' => $result['group']['id'],
                'group_name' => $result['group']['name'],
            ],
        ], 200);
    }

    public function ignoreInvitation(Request $request, int $invitationId)
    {
        $group = $this->membershipService->ignoreInvitation($request->user(), $invitationId);

        if (! $group instanceof Group) {
            return response()->json([
                'status' => 'error',
                'message' => 'Invitation not found.',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Invitation ignored successfully.',
        ], 200);
    }

    public function invitationRequests(Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $perPage = max(1, min((int) ($request->input('limit') ?? $request->input('per_page') ?? 10), 100));
        $page = max(1, (int) $request->integer('page', 1));
        $useOffsetPage = ! $request->filled('cursor') && $request->has('page') && $page > 1;

        $baseQuery = GroupInvitation::query()
            ->where('invited_user_id', $request->user()->id)
            ->whereHas('inviter', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->whereHas('group.creator', fn ($q) => $q->whereNull('deleted_at')->visibleToMembers())
            ->whereHas('group', fn ($q) => $q->whereNull('groups.suspended_at'))
            ->with([
                'group' => function ($query): void {
                    $query->select('id', 'name', 'type', 'logo', 'creator_id', 'description')
                        ->withCount(['members as member_count' => function ($q): void {
                            $q->where('group_users.status', 'active');
                        }]);
                },
                'inviter:id,username,first_name,last_name,title,profile_image',
            ])
            ->when($search !== '', function ($query) use ($search): void {
                $query->whereHas('group', function ($groupQuery) use ($search): void {
                    $groupQuery->where('name', 'like', '%'.$search.'%');
                });
            })
            ->latest('id');

        if ($useOffsetPage) {
            $invitations = $baseQuery->paginate($perPage, page: $page);
            $totalInvitations = $invitations->total();
            $currentPage = $invitations->currentPage();
            $lastPage = $invitations->lastPage();
            $paginationMeta = [
                'per_page' => $invitations->perPage(),
                'next_cursor' => null,
                'prev_cursor' => null,
                'has_more_pages' => $invitations->hasMorePages(),
                'total' => $totalInvitations,
            ];
        } else {
            $totalInvitations = (clone $baseQuery)->count();
            $invitations = $baseQuery->cursorPaginate(perPage: $perPage, cursor: $request->input('cursor'));
            $currentPage = 1;
            $lastPage = $totalInvitations > 0 ? (int) ceil($totalInvitations / $perPage) : 0;
            $paginationMeta = $this->cursorPaginationMeta($invitations, $totalInvitations);
        }

        $data = $invitations->getCollection()
            ->map(function (GroupInvitation $invitation): array {
                $inviterName = trim(($invitation->inviter?->first_name ?? '').' '.($invitation->inviter?->last_name ?? ''));
                $inviterUsername = $invitation->inviter?->username ?? '';

                return [
                    'invitation_id' => $invitation->id,
                    'group' => [
                        'id' => $invitation->group?->id,
                        'name' => $invitation->group?->name,
                        'type' => $invitation->group?->type,
                        'logo_url' => $invitation->group?->logo_url,
                        'description' => $invitation->group?->description,
                        'member_count' => (int) ($invitation->group?->member_count ?? 0),
                    ],
                    'inviter' => [
                        'id' => $invitation->inviter?->id,
                        'username' => $inviterUsername,
                        'name' => $inviterName,
                        'title' => $invitation->inviter?->title,
                        'profile_image_url' => $invitation->inviter?->profile_image_url,
                        'has_verified_badge' => (bool) $invitation->inviter?->has_verified_badge,
                    ],
                    'requested_at' => $invitation->created_at?->toDateTimeString(),
                ];
            })
            ->values();

        if ($totalInvitations === 0) {
            return response()->json([
                'success' => true,
                'message' => 'No pending group invitations found.',
                'status' => 'success',
                'data' => [],
                'stats' => [
                    'total_invitations' => 0,
                ],
                'total' => 0,
                'limit' => $perPage,
                'current_page' => $currentPage,
                'total_page' => 0,
                'last_page' => 0,
                'pagination' => $paginationMeta,
                'filters' => [
                    'search' => $search !== '' ? $search : null,
                ],
            ], 200);
        }

        return response()->json([
            'success' => true,
            'message' => 'Group invitations retrieved successfully.',
            'status' => 'success',
            'data' => $data,
            'stats' => [
                'total_invitations' => $totalInvitations,
            ],
            'total' => $totalInvitations,
            'limit' => $invitations->perPage(),
            'current_page' => $currentPage,
            'total_page' => $lastPage,
            'last_page' => $lastPage,
            'pagination' => $paginationMeta,
            'filters' => [
                'search' => $search !== '' ? $search : null,
            ],
        ], 200);
    }

    /**
     * What the creator of a suspended group is told on the group page.
     *
     * @return array{is_suspended: bool, suspension_reason: string|null, suspended_at: string|null}
     */
    private function moderationState(Group $group): array
    {
        return [
            'is_suspended' => $group->isSuspended(),
            'suspension_reason' => $group->isSuspended() ? $group->suspension_reason : null,
            'suspended_at' => $group->suspended_at?->toIso8601String(),
        ];
    }

    private function suspendedResponse(): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => 'This group is suspended. Invitations are unavailable until it is restored.',
        ], 403);
    }

    /**
     * A suspended group is frozen as it was when Trust & Safety reviewed it:
     * its admins cannot edit it, change its images or moderate members.
     */
    private function lockedWhileSuspendedResponse(): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => 'This group is suspended and cannot be changed until it is restored. Please contact support if you believe this is a mistake.',
        ], 403);
    }

    private function cursorPaginationMeta($paginator, int $total): array
    {
        return [
            'per_page' => $paginator->perPage(),
            'next_cursor' => $paginator->nextCursor()?->encode(),
            'prev_cursor' => $paginator->previousCursor()?->encode(),
            'has_more_pages' => $paginator->hasMorePages(),
            'total' => $total,
        ];
    }

    private function canInviteToGroup(Group $group, int $userId): bool
    {
        // One rule for who sees the invite list and who may send invitations.
        return $this->membershipService->canInviteToGroup($group, $userId);
    }

    private function pendingInvitationUserIds(int $groupId): Collection
    {
        return GroupInvitation::query()
            ->where('group_id', $groupId)
            ->pluck('invited_user_id')
            ->map(fn ($userId): int => (int) $userId)
            ->values();
    }

    private function deleteGroupInvitationNotification(User $user, int $groupId): void
    {
        $user->notifications()
            ->where('type', GroupInvitationNotification::class)
            ->where('data->group_id', $groupId)
            ->delete();
    }

    private function connectedUserIds(int $userId): Collection
    {
        return Connection::query()
            ->accepted()
            ->where(function ($query) use ($userId): void {
                $query->where('sender_id', $userId)
                    ->orWhere('receiver_id', $userId);
            })
            ->whereHas('sender', fn ($q) => $q->whereNull('deleted_at'))
            ->whereHas('receiver', fn ($q) => $q->whereNull('deleted_at'))
            ->get(['sender_id', 'receiver_id'])
            ->toBase()
            ->map(fn (Connection $connectionRequest): int => (int) ($connectionRequest->sender_id === $userId
                ? $connectionRequest->receiver_id
                : $connectionRequest->sender_id))
            ->unique()
            ->values();
    }

    public function toggleNotificationStatus(Request $request, $groupId): JsonResponse
    {
        $validated = $request->validate([
            'notification_status' => ['sometimes', 'boolean'],
        ]);

        $user = $request->user();

        $groupUser = GroupUser::query()
            ->where('user_id', $user->id)
            ->where('group_id', $groupId)
            ->firstOrFail();

        // Set the value the member chose; with no value sent, keep the old toggle behaviour.
        $groupUser->update([
            'notification_status' => array_key_exists('notification_status', $validated)
                ? (bool) $validated['notification_status']
                : ! $groupUser->notification_status,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Group notification status updated successfully!',
            'data' => [
                'group_id' => $groupUser->group_id,
                'notification_status' => $groupUser->notification_status,
            ],
        ], 200);
    }

    public function banUser(Request $request, $groupId, $userId)
    {
        $group = Group::findByIdentifierOrFail($groupId);

        $currentUser = $request->user();

        $isAdmin = $group->creator_id === $currentUser->id ||
            $group->members()
                ->where('users.id', $currentUser->id)
                ->wherePivot('role', 'admin')
                ->exists();

        if (! $isAdmin) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized! Only admins can ban users.'], 403);
        }

        if ($group->isSuspended()) {
            return $this->lockedWhileSuspendedResponse();
        }

        if ($userId == $currentUser->id || $userId == $group->creator_id) {
            return response()->json(['status' => 'error', 'message' => 'Invalid action.'], 422);
        }

        $membership = $group->members()->where('users.id', $userId)->first();

        if (! $membership) {
            return response()->json([
                'status' => 'error',
                'message' => 'This user is not a member of this group.',
            ], 404);
        }

        if ($membership->pivot->status === 'banned') {
            return response()->json([
                'status' => 'error',
                'message' => 'User is already banned.',
            ], 400);
        }

        $group->members()->updateExistingPivot($userId, ['status' => 'banned']);

        return response()->json([
            'status' => 'success',
            'message' => 'User has been banned from the group successfully.',
        ], 200);
    }

    public function groupList(Request $request)
    {
        $user = auth('api')->user();

        $groups = Group::query()
            ->notSuspended()
            ->where(function ($query) use ($user): void {

                $query->where('creator_id', $user->id)
                    ->orWhereHas('users', function ($q) use ($user): void {
                        $q->where('users.id', $user->id)
                            ->where('group_users.status', '!=', 'banned');
                    });
            })
            ->select('id', 'name', 'slug', 'logo', 'description', 'creator_id')
            ->latest()
            ->get();

        return response()->json([
            'status' => true,
            'data' => $groups,
        ]);
    }
}
