<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Models\ContentOwnershipTransfer;
use App\Models\Group;
use App\Models\Industry;
use App\Models\Publication;
use App\Models\User;
use App\Services\Security\SecurityAuditService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Keeps groups, company pages and publications alive when their owner's account
 * is deleted: they pass to the platform account, and an admin can then give
 * them to a new owner (or, for groups, promote a member to group admin).
 */
class ContentOwnershipService
{
    public function __construct(private readonly SecurityAuditService $audit) {}

    /**
     * The admin account that holds content nobody owns: PLATFORM_OWNER_EMAIL, else the oldest admin.
     */
    public function platformOwner(): User
    {
        $email = config('app.platform_owner_email');
        $admins = User::query()->whereHas('roles', fn ($q) => $q->where('name', 'admin'));

        $owner = ($email ? (clone $admins)->where('email', $email)->first() : null)
            ?? $admins->orderBy('id')->first();

        if ($owner === null) {
            throw new RuntimeException('No admin account exists to take over content from deleted accounts.');
        }

        return $owner;
    }

    /**
     * Ids of the admin accounts; content they own is "platform-owned".
     *
     * @return list<int>
     */
    public function platformOwnerIds(): array
    {
        return User::query()->whereHas('roles', fn ($q) => $q->where('name', 'admin'))->pluck('id')->all();
    }

    /**
     * Hand everything the member owns to the platform account. Runs inside the purge transaction,
     * before the account is anonymised, so the previous owner's name is still known.
     *
     * @return array{groups: int, companies: int, publications: int}
     */
    public function handOverToPlatform(User $from, ?User $actor = null): array
    {
        $owner = $this->platformOwner();
        $counts = ['groups' => 0, 'companies' => 0, 'publications' => 0];

        Group::query()->where('creator_id', $from->id)->get()->each(function (Group $group) use ($from, $owner, $actor, &$counts): void {
            $group->forceFill(['creator_id' => $owner->id])->save();
            $this->record('group', $group->id, $from, $owner, ContentOwnershipTransfer::REASON_ACCOUNT_DELETED, null, $actor);
            $counts['groups']++;
        });

        Industry::query()->where('created_by', $from->id)->get()->each(function (Industry $industry) use ($from, $owner, $actor, &$counts): void {
            $industry->forceFill(['created_by' => $owner->id])->save();
            $this->record('company', $industry->id, $from, $owner, ContentOwnershipTransfer::REASON_ACCOUNT_DELETED, null, $actor);
            $counts['companies']++;
        });

        Publication::withTrashed()->where('creator_id', $from->id)->whereNull('industry_id')->get()
            ->each(function (Publication $publication) use ($from, $owner, $actor, &$counts): void {
                $publication->forceFill(['creator_id' => $owner->id])->saveQuietly();
                $this->record('publication', $publication->id, $from, $owner, ContentOwnershipTransfer::REASON_ACCOUNT_DELETED, null, $actor);
                $counts['publications']++;
            });

        return $counts;
    }

    /**
     * Give a platform-owned group, company page or publication to a member.
     *
     * @throws ValidationException when the item is not platform-owned or the member cannot own it
     */
    public function transfer(string $type, int $id, User $newOwner, User $actor, ?string $note = null): Model
    {
        $item = $this->findPlatformOwned($type, $id);
        $this->assertCanOwn($newOwner);

        if ($type === 'company' && Industry::query()->where('created_by', $newOwner->id)->exists()) {
            throw ValidationException::withMessages([
                'new_owner_id' => 'This member already runs a company page. A member can own only one.',
            ]);
        }

        $previousOwner = User::withTrashed()->find($this->ownerId($type, $item));

        DB::transaction(function () use ($type, $item, $newOwner, $previousOwner, $actor, $note): void {
            match ($type) {
                'group' => $this->giveGroup($item, $newOwner),
                'company' => $item->forceFill(['created_by' => $newOwner->id])->save(),
                'publication' => $item->forceFill(['creator_id' => $newOwner->id])->saveQuietly(),
            };

            $this->record($type, $item->getKey(), $previousOwner, $newOwner, ContentOwnershipTransfer::REASON_ADMIN_REASSIGNED, $note, $actor);
        });

        $this->audit->log($actor, 'admin.content.ownership_transferred', [
            'type' => $type,
            'id' => $item->getKey(),
            'new_owner_id' => $newOwner->id,
        ], 'warning');

        return $item->refresh();
    }

    /**
     * Promote an active member of a platform-owned group to group admin.
     *
     * @throws ValidationException when the person is not an active member
     */
    public function makeGroupAdmin(int $groupId, User $member, User $actor): void
    {
        /** @var Group $group */
        $group = $this->findPlatformOwned('group', $groupId);
        $this->assertCanOwn($member, 'user_id');

        $updated = DB::table('group_users')
            ->where('group_id', $group->id)
            ->where('user_id', $member->id)
            ->where('status', 'active')
            ->update(['role' => 'admin', 'updated_at' => now()]);

        if ($updated === 0) {
            throw ValidationException::withMessages([
                'user_id' => 'Only an active member of this group can be made a group admin.',
            ]);
        }

        $this->audit->log($actor, 'admin.group.admin_assigned', [
            'group_id' => $group->id,
            'user_id' => $member->id,
        ], 'info');
    }

    private function giveGroup(Group $group, User $newOwner): void
    {
        $group->forceFill(['creator_id' => $newOwner->id])->save();

        // The owner always runs the group, so they are an active admin member.
        $membership = DB::table('group_users')->where('group_id', $group->id)->where('user_id', $newOwner->id);
        if ((clone $membership)->exists()) {
            $membership->update(['role' => 'admin', 'status' => 'active', 'updated_at' => now()]);
        } else {
            DB::table('group_users')->insert([
                'group_id' => $group->id,
                'user_id' => $newOwner->id,
                'role' => 'admin',
                'status' => 'active',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function findPlatformOwned(string $type, int $id): Model
    {
        $item = match ($type) {
            'group' => Group::query()->find($id),
            'company' => Industry::query()->find($id),
            'publication' => Publication::query()->whereNull('industry_id')->find($id),
            default => null,
        };

        if ($item === null) {
            abort(404, 'Not found.');
        }

        if (! in_array($this->ownerId($type, $item), $this->platformOwnerIds(), true)) {
            throw ValidationException::withMessages([
                'item' => 'Only content held by the platform can be reassigned here. It still has an owner.',
            ]);
        }

        return $item;
    }

    private function ownerId(string $type, Model $item): ?int
    {
        $value = match ($type) {
            'group' => $item->getAttribute('creator_id'),
            'company' => $item->getAttribute('created_by'),
            'publication' => $item->getAttribute('creator_id'),
        };

        return $value === null ? null : (int) $value;
    }

    private function assertCanOwn(User $member, string $field = 'new_owner_id'): void
    {
        $problem = match (true) {
            $member->hasRole('admin') => 'Choose a member, not an admin account.',
            $member->trashed() || $member->purged_at !== null => 'This account is closed.',
            (bool) $member->is_suspended => 'This account is suspended.',
            ! $member->profile()->exists() => 'This person has not finished signing up yet.',
            default => null,
        };

        if ($problem !== null) {
            throw ValidationException::withMessages([$field => $problem]);
        }
    }

    private function record(string $type, int $id, ?User $from, ?User $to, string $reason, ?string $note, ?User $actor): void
    {
        ContentOwnershipTransfer::query()->create([
            'ownable_type' => $type,
            'ownable_id' => $id,
            'from_user_id' => $from?->id,
            'from_name' => $from ? trim(($from->first_name ?? '').' '.($from->last_name ?? '')) ?: $from->email : null,
            'from_email' => $from?->email,
            'to_user_id' => $to?->id,
            'reason' => $reason,
            'note' => $note,
            'actor_id' => $actor?->id,
        ]);
    }
}
