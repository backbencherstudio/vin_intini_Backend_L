<?php

namespace Tests\Feature\Api\Admin;

use App\Models\DeletedAccountLog;
use App\Models\Publication;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Account\AccountPurgeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PlatformContentTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $adminRole = Role::create(['name' => 'admin', 'guard_name' => 'api']);
        Role::create(['name' => 'user', 'guard_name' => 'api']);

        $this->admin = User::factory()->create(['email' => 'admin@gmail.com']);
        $this->admin->assignRole($adminRole);
    }

    private function member(array $attributes = [], bool $onboarded = true): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole('user');
        if ($onboarded) {
            UserProfile::create(['user_id' => $user->id]);
        }

        return $user;
    }

    private function group(int $ownerId, string $name = 'Clinicians'): int
    {
        return DB::table('groups')->insertGetId([
            'creator_id' => $ownerId, 'name' => $name, 'slug' => str($name)->slug().'-'.$ownerId,
            'description' => 'A group', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function company(int $ownerId, string $name = 'Acme Labs'): int
    {
        return DB::table('industries')->insertGetId([
            'created_by' => $ownerId, 'name' => $name, 'slug' => str($name)->slug().'-'.$ownerId,
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function purgeClosedAccount(User $user): void
    {
        DeletedAccountLog::create([
            'user_id' => $user->id, 'user_name' => $user->first_name.' '.$user->last_name, 'user_email' => $user->email,
            'reason' => 'Leaving', 'requested_at' => now()->subDays(31), 'permanent_delete_at' => now()->subDay(),
        ]);
        $user->delete();
        $this->artisan('accounts:purge-closed')->assertSuccessful();
    }

    public function test_a_deleted_members_groups_company_page_and_publications_pass_to_the_platform(): void
    {
        $leaver = $this->member(['first_name' => 'Lea', 'last_name' => 'Ver', 'email' => 'lea@test.com']);
        $groupId = $this->group($leaver->id);
        $companyId = $this->company($leaver->id);
        $publication = Publication::factory()->create(['creator_id' => $leaver->id, 'industry_id' => null]);

        $this->purgeClosedAccount($leaver);

        $this->assertDatabaseHas('groups', ['id' => $groupId, 'creator_id' => $this->admin->id]);
        $this->assertDatabaseHas('industries', ['id' => $companyId, 'created_by' => $this->admin->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('publications', ['id' => $publication->id, 'creator_id' => $this->admin->id, 'deleted_at' => null]);

        foreach (['group' => $groupId, 'company' => $companyId, 'publication' => $publication->id] as $type => $id) {
            $this->actingAs($this->admin, 'api')
                ->getJson("/api/admin/user-manage/platform-content?type={$type}")
                ->assertOk()
                ->assertJsonPath('data.0.id', $id)
                ->assertJsonPath('data.0.previous_owner.name', 'Lea Ver')
                ->assertJsonPath('data.0.previous_owner.email', 'lea@test.com')
                ->assertJsonPath("counts.{$type}", 1);
        }
    }

    public function test_admin_gives_a_platform_group_a_new_owner_who_becomes_its_admin(): void
    {
        $groupId = $this->group($this->admin->id);
        $newOwner = $this->member();

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/platform-content/group/{$groupId}/transfer", ['new_owner_id' => $newOwner->id, 'note' => 'Most active member'])
            ->assertOk();

        $this->assertDatabaseHas('groups', ['id' => $groupId, 'creator_id' => $newOwner->id]);
        $this->assertDatabaseHas('group_users', ['group_id' => $groupId, 'user_id' => $newOwner->id, 'role' => 'admin', 'status' => 'active']);
        $this->assertDatabaseHas('content_ownership_transfers', [
            'ownable_type' => 'group', 'ownable_id' => $groupId, 'to_user_id' => $newOwner->id,
            'reason' => 'admin_reassigned', 'note' => 'Most active member', 'actor_id' => $this->admin->id,
        ]);
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'admin.content.ownership_transferred']);
    }

    public function test_admin_gives_a_company_page_and_a_publication_new_owners(): void
    {
        $companyId = $this->company($this->admin->id);
        $publication = Publication::factory()->create(['creator_id' => $this->admin->id, 'industry_id' => null]);
        $owner = $this->member();

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/platform-content/company/{$companyId}/transfer", ['new_owner_id' => $owner->id])
            ->assertOk();
        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/platform-content/publication/{$publication->id}/transfer", ['new_owner_id' => $owner->id])
            ->assertOk();

        $this->assertDatabaseHas('industries', ['id' => $companyId, 'created_by' => $owner->id]);
        $this->assertDatabaseHas('publications', ['id' => $publication->id, 'creator_id' => $owner->id]);
    }

    public function test_a_member_can_run_only_one_company_page(): void
    {
        $owner = $this->member();
        $this->company($owner->id, 'Own Co');
        $platformCompany = $this->company($this->admin->id);

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/platform-content/company/{$platformCompany}/transfer", ['new_owner_id' => $owner->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('new_owner_id');
    }

    public function test_new_owners_must_be_active_onboarded_members(): void
    {
        $groupId = $this->group($this->admin->id);
        $suspended = $this->member(['is_suspended' => true]);
        $incomplete = $this->member([], onboarded: false);
        $otherAdmin = User::factory()->create();
        $otherAdmin->assignRole('admin');

        foreach ([$suspended, $incomplete, $otherAdmin] as $candidate) {
            $this->actingAs($this->admin, 'api')
                ->postJson("/api/admin/user-manage/platform-content/group/{$groupId}/transfer", ['new_owner_id' => $candidate->id])
                ->assertStatus(422)
                ->assertJsonValidationErrors('new_owner_id');
        }

        $this->assertDatabaseHas('groups', ['id' => $groupId, 'creator_id' => $this->admin->id]);
    }

    public function test_content_a_member_still_owns_cannot_be_reassigned_here(): void
    {
        $owner = $this->member();
        $groupId = $this->group($owner->id);

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/platform-content/group/{$groupId}/transfer", ['new_owner_id' => $this->member()->id])
            ->assertStatus(422);

        $this->assertDatabaseHas('groups', ['id' => $groupId, 'creator_id' => $owner->id]);
    }

    public function test_admin_promotes_an_active_member_to_group_admin(): void
    {
        $groupId = $this->group($this->admin->id);
        $member = $this->member();
        $outsider = $this->member();
        DB::table('group_users')->insert([
            'group_id' => $groupId, 'user_id' => $member->id, 'role' => 'member', 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/platform-content/group/{$groupId}/admins", ['user_id' => $member->id])
            ->assertOk();
        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/platform-content/group/{$groupId}/admins", ['user_id' => $outsider->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('user_id');

        $this->assertDatabaseHas('group_users', ['group_id' => $groupId, 'user_id' => $member->id, 'role' => 'admin']);
    }

    public function test_members_cannot_use_the_platform_content_api(): void
    {
        $member = $this->member();

        $this->actingAs($member, 'api')
            ->getJson('/api/admin/user-manage/platform-content')
            ->assertForbidden();
    }

    public function test_purge_still_runs_and_keeps_content_when_the_member_owned_nothing(): void
    {
        $leaver = $this->member();

        $this->purgeClosedAccount($leaver);

        $this->assertNotNull(User::withTrashed()->find($leaver->id)->purged_at);
        $this->assertSame(0, DB::table('content_ownership_transfers')->count());
        $this->assertSame(AccountPurgeService::ANONYMOUS_FIRST_NAME, User::withTrashed()->find($leaver->id)->first_name);
    }
}
