<?php

namespace Tests\Feature\Api;

use App\Models\Company;
use App\Models\Connection;
use App\Models\Education;
use App\Models\Experience;
use App\Models\Institution;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class NumericUsernameLookupTest extends TestCase
{
    use RefreshDatabase;

    public function test_username_with_leading_digits_like_1_1_does_not_collide_with_admin_id_1(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);
        $userRole = Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);

        // Create Admin first so it occupies the lowest primary key (id = 1 in fresh DB)
        $admin = User::factory()->create([
            'is_verified' => true,
            'first_name' => 'Super',
            'last_name' => 'Admin',
            'username' => 'super-admin',
        ]);
        $admin->assignRole($adminRole);

        $viewer = $this->createCompletedUser($userRole, 'Viewer', 'User', 'viewer-user');
        $target = $this->createCompletedUser($userRole, '1', '1', '1-1');

        // Ensure target user has a distinct id matching the numeric prefix scenario (e.g. target->id !== admin->id)
        $this->assertNotSame($admin->id, $target->id);

        // Even if we explicitly test against admin->id prefix: "<adminId>-1"
        $target->update(['username' => $admin->id.'-1']);
        $slugUsername = $target->username;

        // Profile lookup by username '<adminId>-1' must resolve $target, NOT $admin
        $this->actingAs($viewer, 'api')
            ->getJson("/api/profile/{$slugUsername}")
            ->assertOk()
            ->assertJsonPath('data.id', $target->id)
            ->assertJsonPath('data.username', $slugUsername);

        // Profile lookup by numeric ID still resolves $target
        $this->actingAs($viewer, 'api')
            ->getJson("/api/profile/{$target->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $target->id);

        // Timeline, educations, and experiences endpoints also resolve $target by '<adminId>-1'
        $this->actingAs($viewer, 'api')
            ->getJson("/api/timeline/{$slugUsername}")
            ->assertOk();

        $this->actingAs($viewer, 'api')
            ->getJson("/api/user-educations/{$slugUsername}")
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $this->actingAs($viewer, 'api')
            ->getJson("/api/user-experiences/{$slugUsername}")
            ->assertOk()
            ->assertJsonPath('status', 'success');

        // Follow and unfollow resolve $target rather than colliding with $admin
        $this->actingAs($viewer, 'api')
            ->postJson("/api/connections/{$slugUsername}/follow")
            ->assertCreated()
            ->assertJsonPath('data.user.id', $target->id);

        $this->actingAs($viewer, 'api')
            ->deleteJson("/api/connections/{$slugUsername}/unfollow")
            ->assertOk()
            ->assertJsonPath('data.user.id', $target->id);

        // Connection removal must remove connection with $target rather than matching Connection id = <adminId>
        Connection::create([
            'sender_id' => $viewer->id,
            'receiver_id' => $admin->id,
            'status' => Connection::STATUS_ACCEPTED,
        ]);
        Connection::create([
            'sender_id' => $viewer->id,
            'receiver_id' => $target->id,
            'status' => Connection::STATUS_ACCEPTED,
        ]);

        $this->actingAs($viewer, 'api')
            ->deleteJson("/api/connections/{$slugUsername}/remove")
            ->assertOk();

        $this->assertDatabaseHas('connections', [
            'sender_id' => $viewer->id,
            'receiver_id' => $admin->id,
        ]);
        $this->assertDatabaseMissing('connections', [
            'sender_id' => $viewer->id,
            'receiver_id' => $target->id,
        ]);
    }

    private function createCompletedUser(Role $role, string $firstName, string $lastName, string $username): User
    {
        $user = User::factory()->create([
            'is_verified' => true,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'username' => $username,
            'title' => 'Researcher',
            'profile_image' => 'profile_photos/test.jpg',
        ]);
        $user->assignRole($role);

        UserProfile::create([
            'user_id' => $user->id,
            'interests' => ['Psychology'],
            'about' => 'Profile bio',
            'setup_education_completed' => true,
            'setup_alerts_completed' => true,
        ]);

        $institution = Institution::firstOrCreate(
            ['name' => 'Mind Unite Institute'],
            ['type' => 'University', 'country' => 'Bangladesh', 'is_verified' => true],
        );
        Education::create([
            'user_id' => $user->id,
            'institution_id' => $institution->id,
            'degree' => 'BSc',
            'field_study' => 'Psychology',
            'start_month' => 'January',
            'start_year' => '2020',
            'is_current' => true,
        ]);

        $company = Company::firstOrCreate(
            ['name' => 'Mind Unite Lab'],
            ['is_verified' => true],
        );
        Experience::factory()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'title' => 'Researcher',
            'employment_type' => 'Full-time',
            'start_date' => '2022-01-01',
            'is_current' => true,
        ]);

        return $user;
    }
}
