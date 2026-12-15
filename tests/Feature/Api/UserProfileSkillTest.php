<?php

namespace Tests\Feature\Api;

use App\Models\Company;
use App\Models\Connection;
use App\Models\Education;
use App\Models\Experience;
use App\Models\Institution;
use App\Models\Skill;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class UserProfileSkillTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_show_returns_requested_profile_fields(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::create([
            'name' => 'user',
            'guard_name' => 'api',
        ]);

        $user = User::factory()->create([
            'is_verified' => true,
            'first_name' => 'Niaz',
            'last_name' => 'Ahmed',
            'title' => 'Designer',
        ]);
        $user->assignRole($role);

        $skillLaravel = Skill::create(['name' => 'Laravel']);
        $skillPhp = Skill::create(['name' => 'PHP']);
        $company = Company::factory()->create(['name' => 'Softvence Delta']);
        $currentPosition = Experience::factory()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'title' => 'Senior Designer',
        ]);

        UserProfile::create([
            'user_id' => $user->id,
            'country' => 'Bangladesh',
            'skills_id' => [$skillLaravel->id, $skillPhp->id],
            // current_position_id points at companies since migration 2026_05_02_110554.
            'current_position_id' => $company->id,
        ]);

        $response = $this->actingAs($user, 'api')->getJson('/api/profile');

        $response
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.first_name', 'Niaz')
            ->assertJsonPath('data.last_name', 'Ahmed')
            ->assertJsonPath('data.title', 'Designer')
            ->assertJsonPath('data.country', 'Bangladesh')
            ->assertJsonPath('data.current_position_id', $company->id)
            ->assertJsonPath('data.current_position.id', $company->id)
            ->assertJsonPath('data.current_position.name', 'Softvence Delta')
            ->assertJsonCount(2, 'data.skills')
            ->assertJsonPath('data.skills.0.name', 'Laravel')
            ->assertJsonPath('data.skills.1.name', 'PHP');
    }

    public function test_user_can_update_current_position_in_profile(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::create([
            'name' => 'user',
            'guard_name' => 'api',
        ]);

        $user = User::factory()->create([
            'is_verified' => true,
        ]);
        $user->assignRole($role);

        $company = Company::factory()->create(['name' => 'Acme Corp']);
        $experience = Experience::factory()->create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'title' => 'Lead Engineer',
        ]);

        UserProfile::create([
            'user_id' => $user->id,
            'country' => 'Bangladesh',
        ]);

        // The update takes a company id the member has an experience at.
        $this->assertSame($company->id, $experience->company_id);

        $response = $this->actingAs($user, 'api')->putJson('/api/profile/update', [
            'current_position_id' => $company->id,
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.profile.current_position_id', $company->id);

        $showResponse = $this->actingAs($user, 'api')->getJson('/api/profile');

        $showResponse
            ->assertOk()
            ->assertJsonPath('data.current_position_id', $company->id)
            ->assertJsonPath('data.current_position.id', $company->id)
            ->assertJsonPath('data.current_position.name', 'Acme Corp');
    }

    public function test_user_can_update_current_institute_in_profile(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::create([
            'name' => 'user',
            'guard_name' => 'api',
        ]);

        $user = User::factory()->create([
            'is_verified' => true,
        ]);
        $user->assignRole($role);

        $institution = Institution::create([
            'name' => 'Daffodil International University',
            'type' => 'University',
            'country' => 'Bangladesh',
            'website' => 'https://daffodilvarsity.edu.bd',
        ]);

        Education::create([
            'user_id' => $user->id,
            'institution_id' => $institution->id,
            'degree' => 'BSc',
            'field_study' => 'Computer Science',
            'start_month' => 'January',
            'start_year' => '2022',
            'end_month' => null,
            'end_year' => null,
            'grade' => null,
            'description' => null,
            'activities' => null,
            'is_current' => true,
            'skills_id' => [],
        ]);

        UserProfile::create([
            'user_id' => $user->id,
            'country' => 'Bangladesh',
        ]);

        $response = $this->actingAs($user, 'api')->putJson('/api/profile/update', [
            'current_institute_id' => $institution->id,
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.profile.current_institute_id', $institution->id);

        $showResponse = $this->actingAs($user, 'api')->getJson('/api/profile');

        $showResponse
            ->assertOk()
            ->assertJsonPath('data.current_institute_id', $institution->id)
            ->assertJsonPath('data.current_institute.name', 'Daffodil International University');
    }

    public function test_user_can_update_profile_with_up_to_five_skills(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::create([
            'name' => 'user',
            'guard_name' => 'api',
        ]);

        $user = User::factory()->create([
            'is_verified' => true,
        ]);
        $user->assignRole($role);

        UserProfile::create([
            'user_id' => $user->id,
            'country' => 'Bangladesh',
        ]);

        $response = $this->actingAs($user, 'api')->putJson('/api/profile/update', [
            'skills' => ['Laravel', 'PHP', 'Vue', 'MySQL', 'Docker'],
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(5, 'data.profile.skills_id');
    }

    public function test_user_cannot_update_profile_with_more_than_five_skills(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::create([
            'name' => 'user',
            'guard_name' => 'api',
        ]);

        $user = User::factory()->create([
            'is_verified' => true,
        ]);
        $user->assignRole($role);

        UserProfile::create([
            'user_id' => $user->id,
            'country' => 'Bangladesh',
        ]);

        $response = $this->actingAs($user, 'api')->putJson('/api/profile/update', [
            'skills' => ['Laravel', 'PHP', 'Vue', 'MySQL', 'Docker', 'Redis'],
        ]);

        $response
            ->assertStatus(422)
            ->assertJsonValidationErrors(['skills']);
    }

    public function test_setup_profile_stores_skill_ids_from_skills_table(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create([
            'is_verified' => true,
        ]);
        // Every member route sits behind role:user (routes/api.php).
        $user->assignRole(Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']));

        $existingSkill = Skill::create(['name' => 'Laravel']);

        $response = $this->actingAs($user, 'api')->postJson('/api/setup-profile', [
            'first_name' => 'Niaz',
            'last_name' => 'Ahmed',
            'title' => 'Designer',
            'country' => 'Bangladesh',
            'profession' => 'UI, UX',
            'interests' => 'Design, Research',
            'study_category' => 'Computer Science',
            'field_study' => 'Software',
            'postal_code' => '1207',
            'highest_degree' => 'BSc',
            'institution' => 'ABC University',
            'graduation_year' => '2024',
            // Onboarding education needs its dates (60ab3a5).
            'start_month' => 'September',
            'start_year' => 2020,
            'is_current' => false,
            'end_month' => 'June',
            'end_year' => 2024,
            'about' => 'Profile setup test',
            'skills' => ['Laravel', 'Figma'],
        ]);

        $newSkillId = Skill::query()->where('name', 'Figma')->value('id');

        $response
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.profile.skills_id.0', $existingSkill->id)
            ->assertJsonPath('data.profile.skills_id.1', $newSkillId);

        $profile = UserProfile::query()->where('user_id', $user->id)->first();

        $this->assertNotNull($profile);
        $this->assertSame([$existingSkill->id, $newSkillId], $profile->skills_id);

        $profile->update([
            'highest_degree' => 'MBA',
            'institution' => 'Different Institute',
            'graduation_year' => '2030',
        ]);

        $institution = Institution::query()->where('name', 'ABC University')->first();

        $this->assertNotNull($institution);
        $this->assertDatabaseHas('educations', [
            'user_id' => $user->id,
            'institution_id' => $institution->id,
            'degree' => 'BSc',
            'field_study' => 'Software',
            'end_year' => '2024',
        ]);

        $meResponse = $this->actingAs($user, 'api')->getJson('/api/me');

        $meResponse
            ->assertOk()
            ->assertJsonPath('success', true)
            // /me no longer exposes the onboarding degree fields; education lives in `educations` (checked above).
            ->assertJsonPath('user.profile.skills.0', 'Figma')
            ->assertJsonPath('user.profile.skills.1', 'Laravel');
    }

    public function test_verified_user_can_get_profile_skill_suggestions(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::create([
            'name' => 'user',
            'guard_name' => 'api',
        ]);

        $user = User::factory()->create([
            'is_verified' => true,
        ]);
        $user->assignRole($role);

        UserProfile::create([
            'user_id' => $user->id,
            'country' => 'Bangladesh',
        ]);

        // Suggestions list only admin-verified skills (f119865).
        Skill::create(['name' => 'JavaScript', 'is_verified' => true]);
        Skill::create(['name' => 'Laravel', 'is_verified' => true]);
        Skill::create(['name' => 'PHP', 'is_verified' => true]);
        Skill::create(['name' => 'Unreviewed Skill', 'is_verified' => false]);

        $defaultResponse = $this->actingAs($user, 'api')->getJson('/api/skill-suggestions');

        $defaultResponse
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.name', 'JavaScript')
            ->assertJsonPath('data.1.name', 'Laravel')
            ->assertJsonPath('data.2.name', 'PHP');

        $searchResponse = $this->actingAs($user, 'api')->getJson('/api/skill-suggestions?search=lar');

        $searchResponse
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Laravel');
    }

    public function test_user_can_update_profile_and_cover_images(): void
    {
        Storage::fake('public');

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::create([
            'name' => 'user',
            'guard_name' => 'api',
        ]);

        $user = User::factory()->create([
            'is_verified' => true,
            'profile_image' => 'profile_photos/old-profile.jpg',
            'cover_image' => 'cover_photos/old-cover.jpg',
        ]);
        $user->assignRole($role);

        UserProfile::create([
            'user_id' => $user->id,
            'country' => 'Bangladesh',
        ]);

        Storage::disk('public')->put('profile_photos/old-profile.jpg', 'old-image');
        Storage::disk('public')->put('cover_photos/old-cover.jpg', 'old-image');

        $response = $this->actingAs($user, 'api')->post('/api/profile/images', [
            'profile_image' => UploadedFile::fake()->image('profile.jpg', 600, 600),
            'cover_image' => UploadedFile::fake()->image('cover.jpg', 1280, 720),
        ], [
            'Accept' => 'application/json',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('message', 'Profile images updated successfully!');

        $user->refresh();

        $this->assertNotNull($user->profile_image);
        $this->assertNotNull($user->cover_image);
        $this->assertStringStartsWith('profile_photos/', $user->profile_image);
        $this->assertStringStartsWith('cover_photos/', $user->cover_image);
        $this->assertNotSame('profile_photos/old-profile.jpg', $user->profile_image);
        $this->assertNotSame('cover_photos/old-cover.jpg', $user->cover_image);

        $this->assertFalse(Storage::disk('public')->exists('profile_photos/old-profile.jpg'));
        $this->assertFalse(Storage::disk('public')->exists('cover_photos/old-cover.jpg'));
        $this->assertTrue(Storage::disk('public')->exists($user->profile_image));
        $this->assertTrue(Storage::disk('public')->exists($user->cover_image));
    }

    public function test_user_cannot_update_images_without_any_image_file(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::create([
            'name' => 'user',
            'guard_name' => 'api',
        ]);

        $user = User::factory()->create([
            'is_verified' => true,
        ]);
        $user->assignRole($role);

        UserProfile::create([
            'user_id' => $user->id,
            'country' => 'Bangladesh',
        ]);

        $response = $this->actingAs($user, 'api')->postJson('/api/profile/images', []);

        $response
            ->assertStatus(422)
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('message', 'At least one image file is required.');
    }

    public function test_two_step_onboarding_succeeds_without_later_profile_fields_and_updates_later(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::create([
            'name' => 'user',
            'guard_name' => 'api',
        ]);

        $user = User::factory()->create([
            'is_verified' => true,
        ]);
        $user->assignRole($role);

        $setupResponse = $this->actingAs($user, 'api')->postJson('/api/setup-profile', [
            'first_name' => 'Ayesha',
            'last_name' => 'Rahman',
            'title' => 'Neuroscience Researcher',
            'country' => 'Bangladesh',
            'postal_code' => '1207',
            'profession' => 'Academic/Researcher',
        ]);

        $setupResponse
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.first_name', 'Ayesha')
            ->assertJsonPath('data.last_name', 'Rahman')
            ->assertJsonPath('data.title', 'Neuroscience Researcher')
            ->assertJsonPath('data.profile.country', 'Bangladesh')
            ->assertJsonPath('data.profile.notify_jobs', true);

        $profileShow = $this->actingAs($user, 'api')->getJson('/api/profile');
        $profileShow
            ->assertOk()
            ->assertJsonPath('data.interests', [])
            ->assertJsonPath('data.notify_jobs', true);

        $updateResponse = $this->actingAs($user, 'api')->putJson('/api/profile/update', [
            'profession' => ['Academic/Researcher', 'Clinical Professional'],
            'interests' => ['Psychology', 'Neuroscience'],
            'notify_jobs' => false,
            'notify_publications' => true,
        ]);

        $updateResponse
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.profile.profession.0', 'Academic/Researcher')
            ->assertJsonPath('data.profile.profession.1', 'Clinical Professional')
            ->assertJsonPath('data.profile.interests.0', 'Psychology')
            ->assertJsonPath('data.profile.interests.1', 'Neuroscience')
            ->assertJsonPath('data.profile.notify_jobs', false);

        /** @var User $viewer */
        $viewer = User::factory()->create(['is_verified' => true]);
        $viewer->assignRole($role);
        UserProfile::create(['user_id' => $viewer->id, 'country' => 'United States']);

        /** @var User $mutual */
        $mutual = User::factory()->create([
            'is_verified' => true,
            'first_name' => 'Md',
            'last_name' => 'Sharif',
        ]);
        $mutual->assignRole($role);
        UserProfile::create(['user_id' => $mutual->id, 'country' => 'Bangladesh']);

        Connection::create([
            'sender_id' => $viewer->id,
            'receiver_id' => $mutual->id,
            'status' => Connection::STATUS_ACCEPTED,
        ]);
        Connection::create([
            'sender_id' => $user->id,
            'receiver_id' => $mutual->id,
            'status' => Connection::STATUS_ACCEPTED,
        ]);

        $publicProfile = $this->actingAs($viewer, 'api')->getJson("/api/profile/{$user->fresh()->username}");
        $publicProfile
            ->assertOk()
            ->assertJsonPath('data.profession.0', 'Academic/Researcher')
            ->assertJsonPath('data.interests.0', 'Psychology')
            ->assertJsonPath('data.mutual_connections.count', 1)
            ->assertJsonPath('data.mutual_connections.preview.0.full_name', 'Md Sharif');
    }

    public function test_setup_checklist_reflects_database_state_for_new_and_completed_profiles(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Storage::fake('public');

        $role = Role::create([
            'name' => 'user',
            'guard_name' => 'api',
        ]);

        // 1. New user via 2-step onboarding starts incomplete (0/4).
        $newUser = User::factory()->create([
            'is_verified' => true,
            'profile_image' => null,
        ]);
        $newUser->assignRole($role);

        $this->actingAs($newUser, 'api')->postJson('/api/setup-profile', [
            'first_name' => 'Nadia',
            'last_name' => 'Karim',
            'title' => 'Graduate Student',
            'country' => 'Bangladesh',
            'profession' => 'Student',
            'notify_jobs' => true,
            'notify_publications' => true,
            'notify_residency' => true,
            'notify_offers' => true,
        ])->assertOk();

        $this->actingAs($newUser, 'api')->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('data.setup_checklist.has_education', false)
            ->assertJsonPath('data.setup_checklist.has_interests', false)
            ->assertJsonPath('data.setup_checklist.has_profile_essentials', false)
            ->assertJsonPath('data.setup_checklist.has_alerts_reviewed', false)
            ->assertJsonPath('data.setup_checklist.completed_count', 0)
            ->assertJsonPath('data.setup_checklist.is_completed', false);

        // 2. Adding education outside Setup checklist does NOT satisfy setup_education_completed.
        $this->actingAs($newUser, 'api')->postJson('/api/education/add', [
            'institution' => 'Dhaka University',
            'degree' => "Bachelor's Degree",
            'field_study' => 'Psychology',
            'start_month' => 'January',
            'start_year' => 2020,
            'end_month' => 'December',
            'end_year' => 2024,
            'is_current' => false,
        ])->assertCreated();

        $this->actingAs($newUser, 'api')->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('data.setup_checklist.has_education', false)
            ->assertJsonPath('data.setup_checklist.completed_count', 0);

        // 3. Adding education from Setup checklist sets setup_education_completed = true in DB.
        $this->actingAs($newUser, 'api')->postJson('/api/education/add', [
            'institution' => 'Harvard University',
            'degree' => "Master's Degree",
            'field_study' => 'Clinical Psychology',
            'start_month' => 'September',
            'start_year' => 2024,
            'is_current' => true,
            'from_setup' => true,
        ])->assertCreated();

        // 4. Completing interests, bio, photo, and alerts reaches 4/4 in DB.
        $this->actingAs($newUser, 'api')->putJson('/api/profile/update', [
            'interests' => ['Neuroscience'],
            'about' => 'Brain health researcher.',
            'notify_jobs' => false,
        ])->assertOk();

        $this->actingAs($newUser, 'api')->post('/api/profile/images', [
            'profile_image' => UploadedFile::fake()->image('avatar.png', 120, 120),
        ])->assertOk();

        $this->actingAs($newUser->fresh(), 'api')->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('data.setup_checklist.has_education', true)
            ->assertJsonPath('data.setup_checklist.has_interests', true)
            ->assertJsonPath('data.setup_checklist.has_profile_essentials', true)
            ->assertJsonPath('data.setup_checklist.has_alerts_reviewed', true)
            ->assertJsonPath('data.setup_checklist.completed_count', 4)
            ->assertJsonPath('data.setup_checklist.is_completed', true);

        // 5. Legacy/already-completed user with DB records does not see setup checklist.
        $legacyUser = User::factory()->create([
            'is_verified' => true,
            'profile_image' => 'profile_photos/legacy.jpg',
        ]);
        $legacyUser->assignRole($role);

        $this->actingAs($legacyUser, 'api')->postJson('/api/setup-profile', [
            'first_name' => 'Legacy',
            'last_name' => 'User',
            'title' => 'Neurologist',
            'country' => 'United States',
            'profession' => 'Clinical Professional',
            'highest_degree' => 'MD',
            'field_study' => 'Neurology',
            'institution' => 'Johns Hopkins University',
            'start_month' => 'January',
            'start_year' => 2015,
            'end_month' => 'December',
            'end_year' => 2019,
            'is_current' => false,
            'interests' => 'Neurology',
            'about' => 'Completed legacy onboarding.',
        ])->assertOk();

        $this->actingAs($legacyUser, 'api')->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('data.setup_checklist.completed_count', 4)
            ->assertJsonPath('data.setup_checklist.is_completed', true);

        // 6. Incomplete user receives 403 PROFILE_SETUP_INCOMPLETE on gated actions, and /api/me exposes setup_checklist.
        $gatedUser = User::factory()->create([
            'is_verified' => true,
            'profile_image' => null,
        ]);
        $gatedUser->assignRole($role);
        UserProfile::create([
            'user_id' => $gatedUser->id,
            'country' => 'Bangladesh',
            'setup_education_completed' => false,
            'setup_alerts_completed' => false,
        ]);

        $this->actingAs($gatedUser, 'api')->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('setup_checklist.is_completed', false)
            ->assertJsonPath('setup_checklist.completed_count', 0);

        $this->actingAs($gatedUser, 'api')->postJson('/api/posts', [
            'description' => 'Should be gated',
        ])
            ->assertForbidden()
            ->assertJsonPath('code', 'PROFILE_SETUP_INCOMPLETE')
            ->assertJsonPath('setup_checklist.is_completed', false);
    }

    public function test_user_cannot_save_empty_interests_in_profile_update(): void
    {
        $role = Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
        $user = User::factory()->create(['is_verified' => true]);
        $user->assignRole($role);

        UserProfile::create([
            'user_id' => $user->id,
            'country' => 'Bangladesh',
            'profession' => ['Student'],
            'interests' => ['Neuroscience'],
        ]);

        $response = $this->actingAs($user, 'api')->putJson('/api/profile/update', [
            'interests' => [],
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['interests']);

        $this->assertSame(['Neuroscience'], $user->profile()->first()->interests);
    }

    public function test_user_cannot_save_empty_about_in_profile_update(): void
    {
        $role = Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
        $user = User::factory()->create(['is_verified' => true]);
        $user->assignRole($role);

        UserProfile::create([
            'user_id' => $user->id,
            'country' => 'Bangladesh',
            'profession' => ['Student'],
            'about' => 'Existing bio',
        ]);

        $this->actingAs($user, 'api')->putJson('/api/profile/update', [
            'about' => '',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['about']);

        $this->actingAs($user, 'api')->putJson('/api/profile/update', [
            'about' => '   ',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['about']);

        $this->assertSame('Existing bio', $user->profile()->first()->about);
    }
}
