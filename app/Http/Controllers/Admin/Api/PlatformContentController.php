<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Models\ContentOwnershipTransfer;
use App\Models\Group;
use App\Models\Industry;
use App\Models\Publication;
use App\Models\User;
use App\Services\Account\ContentOwnershipService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Groups, company pages and publications held by the platform because their
 * owner's account was deleted, and the actions that give them a new owner.
 */
class PlatformContentController extends Controller
{
    public function __construct(private readonly ContentOwnershipService $ownership) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['nullable', 'string', Rule::in(ContentOwnershipTransfer::TYPES)],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $type = $validated['type'] ?? 'group';
        $search = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) ($validated['search'] ?? '')));
        $ownerIds = $this->ownership->platformOwnerIds();

        $query = match ($type) {
            'group' => Group::query()->whereIn('creator_id', $ownerIds)->withCount([
                'members as active_members_count' => fn (Builder $q) => $q->where('group_users.status', 'active'),
            ]),
            'company' => Industry::query()->whereIn('created_by', $ownerIds),
            'publication' => Publication::query()->whereNull('industry_id')->whereIn('creator_id', $ownerIds),
        };

        $titleColumn = $type === 'publication' ? 'title' : 'name';
        if ($search !== '') {
            $query->where($titleColumn, 'like', "%{$search}%");
        }

        // Content handed over most recently first: it is the most likely to need an owner.
        $query->orderByDesc(
            ContentOwnershipTransfer::query()
                ->select('created_at')
                ->where('ownable_type', $type)
                ->whereColumn('ownable_id', $query->getModel()->getQualifiedKeyName())
                ->latest('id')
                ->limit(1)
        )->orderByDesc($query->getModel()->getQualifiedKeyName());

        $page = $query->paginate((int) ($validated['per_page'] ?? 20));
        $history = ContentOwnershipTransfer::query()
            ->where('ownable_type', $type)
            ->whereIn('ownable_id', $page->getCollection()->modelKeys())
            ->where('reason', ContentOwnershipTransfer::REASON_ACCOUNT_DELETED)
            ->latest('id')
            ->get()
            ->unique('ownable_id')
            ->keyBy('ownable_id');

        return response()->json([
            'success' => true,
            'type' => $type,
            'counts' => [
                'group' => Group::query()->whereIn('creator_id', $ownerIds)->count(),
                'company' => Industry::query()->whereIn('created_by', $ownerIds)->count(),
                'publication' => Publication::query()->whereNull('industry_id')->whereIn('creator_id', $ownerIds)->count(),
            ],
            'data' => $page->getCollection()->map(fn (Model $item): array => $this->row($type, $item, $history->get($item->getKey())))->values(),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    public function transfer(Request $request, string $type, int $id): JsonResponse
    {
        abort_unless(in_array($type, ContentOwnershipTransfer::TYPES, true), 404);

        $validated = $request->validate([
            'new_owner_id' => ['required', 'integer'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $newOwner = User::query()->findOrFail($validated['new_owner_id']);
        $this->ownership->transfer($type, $id, $newOwner, $request->user(), $validated['note'] ?? null);

        $name = trim(($newOwner->first_name ?? '').' '.($newOwner->last_name ?? '')) ?: $newOwner->email;

        return response()->json([
            'success' => true,
            'message' => match ($type) {
                'group' => "{$name} now owns this group and is its admin.",
                'company' => "{$name} now owns this company page.",
                'publication' => "{$name} now owns this publication.",
            },
        ]);
    }

    public function makeGroupAdmin(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate(['user_id' => ['required', 'integer']]);
        $member = User::query()->findOrFail($validated['user_id']);

        $this->ownership->makeGroupAdmin($id, $member, $request->user());

        return response()->json([
            'success' => true,
            'message' => (trim(($member->first_name ?? '').' '.($member->last_name ?? '')) ?: $member->email).' is now a group admin.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $type, Model $item, ?ContentOwnershipTransfer $handover): array
    {
        $base = [
            'id' => $item->getKey(),
            'type' => $type,
            'previous_owner' => $handover ? [
                'id' => $handover->from_user_id,
                'name' => $handover->from_name,
                'email' => $handover->from_email,
            ] : null,
            'handed_over_at' => $handover?->created_at?->toIso8601String(),
            'created_at' => $item->getAttribute('created_at')?->toIso8601String(),
        ];

        return $base + match ($type) {
            'group' => [
                'name' => $item->getAttribute('name'),
                'slug' => $item->getAttribute('slug'),
                'image' => $item->getAttribute('logo'),
                'subtitle' => ucfirst((string) $item->getAttribute('type')).' group',
                'members_count' => (int) $item->getAttribute('active_members_count'),
                'is_suspended' => $item->getAttribute('suspended_at') !== null,
            ],
            'company' => [
                'name' => $item->getAttribute('name'),
                'slug' => $item->getAttribute('slug'),
                'image' => $item->getAttribute('logo'),
                'subtitle' => $item->getAttribute('industry'),
                'status' => $item->getAttribute('status'),
            ],
            'publication' => [
                'name' => $item->getAttribute('title'),
                'slug' => $item->getAttribute('slug'),
                'image' => null,
                'subtitle' => ucfirst((string) $item->getAttribute('publication_type')),
                'status' => $item->getAttribute('status'),
            ],
        };
    }
}
