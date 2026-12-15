<?php

namespace Tests\Feature\Api\Admin;

use App\Enums\PlanType;
use App\Models\Company;
use App\Models\Connection;
use App\Models\Education;
use App\Models\Experience;
use App\Models\Industry;
use App\Models\Institution;
use App\Models\LoginActivity;
use App\Models\Plan;
use App\Models\Post;
use App\Models\Skill;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\UserReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Role $adminRole;

    private Role $userRole;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->adminRole = Role::create(['name' => 'admin', 'guard_name' => 'api']);
        $this->userRole = Role::create(['name' => 'user', 'guard_name' => 'api']);

        $this->admin = User::factory()->create([
            'first_name' => 'Admin',
            'last_name' => 'Master',
            'email' => 'admin@gmail.com',
            'is_verified' => true,
        ]);
        $this->admin->assignRole($this->adminRole);
    }

    public function test_non_admin_cannot_access_user_management(): void
    {
        $regularUser = User::factory()->create(['email' => 'user@test.com', 'is_verified' => true]);
        $regularUser->assignRole($this->userRole);

        $response = $this->actingAs($regularUser, 'api')
            ->getJson('/api/admin/user-manage/users?type=basic');

        $response->assertForbidden();
    }

    public function test_admin_can_list_basic_users(): void
    {
        $basicUser = User::factory()->create([
            'first_name' => 'Basic',
            'last_name' => 'Person',
            'email' => 'basic@test.com',
            'is_verified' => true,
        ]);
        $basicUser->assignRole($this->userRole);
        UserProfile::create(['user_id' => $basicUser->id]);

        // Un-onboarded user (no profile) should not appear
        $incompleteUser = User::factory()->create(['email' => 'incomplete@test.com']);
        $incompleteUser->assignRole($this->userRole);

        // Premium user should not appear in basic users
        $premiumPlan = Plan::create([
            'name' => 'Pro User',
            'billing_rate' => 19.99,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'plan_type' => PlanType::PREMIUM,
            'features' => ['build_network'],
        ]);
        $premiumUser = User::factory()->create(['first_name' => 'Premium', 'last_name' => 'User', 'email' => 'premium@test.com']);
        $premiumUser->assignRole($this->userRole);
        UserProfile::create(['user_id' => $premiumUser->id]);
        Subscription::create([
            'user_id' => $premiumUser->id,
            'plan_id' => $premiumPlan->id,
            'status' => 'active',
            'current_period_end' => now()->addMonth(),
        ]);

        $response = $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/users?type=basic');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('total_users', 1)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $basicUser->id)
            ->assertJsonPath('data.0.email', 'basic@test.com')
            ->assertJsonPath('data.0.tier', 'basic');
    }

    public function test_admin_can_list_premium_users(): void
    {
        $premiumPlan = Plan::create([
            'name' => 'Pro User',
            'billing_rate' => 19.99,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'plan_type' => PlanType::PREMIUM,
            'features' => ['build_network'],
        ]);

        $premiumUser = User::factory()->create([
            'first_name' => 'Alice',
            'last_name' => 'Wonder',
            'email' => 'alice@test.com',
            'is_verified' => true,
        ]);
        $premiumUser->assignRole($this->userRole);
        UserProfile::create(['user_id' => $premiumUser->id]);

        Subscription::create([
            'user_id' => $premiumUser->id,
            'plan_id' => $premiumPlan->id,
            'status' => 'active',
            'current_period_end' => now()->addDays(20),
        ]);

        $basicUser = User::factory()->create(['email' => 'basic@test.com']);
        $basicUser->assignRole($this->userRole);
        UserProfile::create(['user_id' => $basicUser->id]);

        $response = $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/users?type=premium');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('total_users', 1)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $premiumUser->id)
            ->assertJsonPath('data.0.plan.name', 'Pro User')
            ->assertJsonPath('data.0.tier', 'premium');
    }

    public function test_admin_can_list_pro_industry_users(): void
    {
        $industryPlan = Plan::create([
            'name' => 'Pro Industries',
            'billing_rate' => 49.99,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'plan_type' => PlanType::INDUSTRY,
            'features' => ['company_profile'],
        ]);

        $industryOwner = User::factory()->create([
            'first_name' => 'Bob',
            'last_name' => 'Builder',
            'email' => 'bob@company.com',
            'is_verified' => true,
        ]);
        $industryOwner->assignRole($this->userRole);
        UserProfile::create(['user_id' => $industryOwner->id]);

        Subscription::create([
            'user_id' => $industryOwner->id,
            'plan_id' => $industryPlan->id,
            'status' => 'active',
            'current_period_end' => now()->addMonth(),
        ]);

        Industry::create([
            'name' => 'Acme Pharma',
            'slug' => 'acme-pharma',
            'created_by' => $industryOwner->id,
            'website' => 'https://acme.com',
        ]);

        $response = $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/users?type=pro_industry');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('tier', 'pro_industry')
            ->assertJsonPath('total_users', 1)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $industryOwner->id)
            ->assertJsonPath('data.0.company.name', 'Acme Pharma')
            ->assertJsonPath('data.0.company.slug', 'acme-pharma')
            ->assertJsonPath('data.0.tier', 'pro_industry');

        // Verify type=industry works as an alias
        $aliasResponse = $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/users?type=industry');

        $aliasResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('tier', 'pro_industry')
            ->assertJsonPath('total_users', 1);
    }

    public function test_admin_can_filter_users_by_search_and_status(): void
    {
        $user1 = User::factory()->create([
            'first_name' => 'David',
            'last_name' => 'Miller',
            'email' => 'david@example.com',
            'is_suspended' => false,
        ]);
        $user1->assignRole($this->userRole);
        UserProfile::create(['user_id' => $user1->id]);

        $user2 = User::factory()->create([
            'first_name' => 'Diana',
            'last_name' => 'Prince',
            'email' => 'diana@example.com',
            'is_suspended' => true,
        ]);
        $user2->assignRole($this->userRole);
        UserProfile::create(['user_id' => $user2->id]);

        // Search test
        $responseSearch = $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/users?type=basic&search=David');
        $responseSearch->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'david@example.com');

        // Status test (suspended only)
        $responseSuspended = $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/users?type=basic&status=suspended');
        $responseSuspended->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'diana@example.com');
    }

    public function test_admin_can_view_detailed_user_data(): void
    {
        $user = User::factory()->create([
            'first_name' => 'Jane',
            'last_name' => 'Doe',
            'email' => 'jane@example.com',
            'mobile' => '+1234567890',
            'title' => 'Clinical Psychologist',
            'is_verified' => true,
        ]);
        $user->assignRole($this->userRole);

        $skill = Skill::create(['name' => 'Cognitive Therapy']);

        UserProfile::create([
            'user_id' => $user->id,
            'about' => 'Experienced clinician',
            'country' => 'USA',
            'address' => '123 Main St',
            'postal_code' => '90210',
            'skills_id' => [$skill->id],
            'profession' => ['Psychologist'],
        ]);

        $company = Company::create(['name' => 'Health Corp']);
        Experience::create([
            'user_id' => $user->id,
            'company_id' => $company->id,
            'title' => 'Senior Therapist',
            'is_current' => true,
            'start_date' => '2023-01-01',
        ]);

        $institution = Institution::create(['name' => 'Harvard University']);
        Education::create([
            'user_id' => $user->id,
            'institution_id' => $institution->id,
            'degree' => 'PhD',
            'field_study' => 'Clinical Psychology',
            'start_month' => '09',
            'start_year' => '2018',
            'is_current' => false,
        ]);

        Post::create([
            'user_id' => $user->id,
            'description' => 'First post',
            'visibility' => 'public',
        ]);

        $hiddenPost = Post::create([
            'user_id' => $user->id,
            'description' => '<p>Hidden &amp; flagged</p>',
            'visibility' => 'public',
        ]);
        $hiddenPost->forceFill(['hidden_at' => now()])->save();

        $otherUser = User::factory()->create();

        UserReport::create([
            'reporter_id' => $otherUser->id,
            'reported_user_id' => $user->id,
            'reportable_type' => UserReport::TYPE_POST,
            'reportable_id' => $hiddenPost->id,
            'reason' => 'spam',
            'status' => UserReport::STATUS_PENDING,
        ]);

        LoginActivity::create([
            'user_id' => $user->id,
            'token_id' => 'details_token_jti',
            'device' => 'Windows',
            'browser' => 'Chrome',
            'login_at' => now()->subHour(),
            'is_active' => true,
        ]);
        Connection::create([
            'sender_id' => $user->id,
            'receiver_id' => $otherUser->id,
            'status' => Connection::STATUS_ACCEPTED,
            'responded_at' => now(),
        ]);

        $response = $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/users/{$user->id}");

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.first_name', 'Jane')
            ->assertJsonPath('data.last_name', 'Doe')
            ->assertJsonPath('data.title', 'Clinical Psychologist')
            ->assertJsonPath('data.profile.about', 'Experienced clinician')
            ->assertJsonPath('data.profile.skills.0.name', 'Cognitive Therapy')
            ->assertJsonPath('data.about', 'Experienced clinician')
            ->assertJsonPath('data.total_connections', 1)
            ->assertJsonPath('data.current_company.name', 'Health Corp')
            ->assertJsonPath('data.graduated_institution.name', 'Harvard University')
            ->assertJsonPath('data.activity.total_posts', 2)
            ->assertJsonPath('data.activity.posts.0.excerpt', 'Hidden & flagged')
            ->assertJsonPath('data.activity.posts.0.is_hidden', true)
            ->assertJsonPath('data.activity.posts.1.description', 'First post')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.is_deleted', false)
            ->assertJsonPath('data.is_admin', false)
            ->assertJsonPath('data.last_login.device', 'Windows')
            ->assertJsonPath('data.last_login.browser', 'Chrome')
            ->assertJsonPath('data.active_sessions', 1)
            ->assertJsonPath('data.moderation.reports_against', 1)
            ->assertJsonPath('data.moderation.open_reports_against', 1)
            ->assertJsonPath('data.moderation.hidden_posts', 1)
            ->assertJsonPath('data.experiences.0.title', 'Senior Therapist')
            ->assertJsonPath('data.experiences.0.company_name', 'Health Corp')
            ->assertJsonPath('data.experiences.0.company.name', 'Health Corp')
            ->assertJsonPath('data.educations.0.degree', 'PhD')
            ->assertJsonPath('data.educations.0.institution_name', 'Harvard University')
            ->assertJsonPath('data.educations.0.institution.name', 'Harvard University')
            ->assertJsonPath('data.stats.posts_count', 2)
            ->assertJsonPath('data.stats.connections_count', 1);
    }

    public function test_admin_can_toggle_suspend_user(): void
    {
        $user = User::factory()->create([
            'email' => 'tobe.suspended@example.com',
            'is_suspended' => false,
        ]);
        $user->assignRole($this->userRole);

        LoginActivity::create([
            'user_id' => $user->id,
            'token_id' => 'sample_token_jti',
            'login_at' => now(),
            'is_active' => true,
        ]);

        // Toggle to suspend
        $responseSuspend = $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/users/{$user->id}/toggle-suspend", ['reason' => 'Repeated spam']);

        $responseSuspend->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.is_suspended', true)
            ->assertJsonPath('data.status', 'suspended');

        $user->refresh();
        $this->assertTrue($user->is_suspended);
        $this->assertNotNull($user->suspended_at);
        $this->assertFalse(LoginActivity::where('user_id', $user->id)->first()->is_active);

        // Toggle to unsuspend
        $responseUnsuspend = $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/users/{$user->id}/toggle-suspend");

        $responseUnsuspend->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.is_suspended', false)
            ->assertJsonPath('data.status', 'active');

        $user->refresh();
        $this->assertFalse($user->is_suspended);
        $this->assertNull($user->suspended_at);
    }

    public function test_admin_can_explicitly_suspend_and_unsuspend(): void
    {
        $user = User::factory()->create(['is_suspended' => false]);
        $user->assignRole($this->userRole);

        // Explicit suspend via payload
        $resSuspend = $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/users/{$user->id}/toggle-suspend", ['is_suspended' => true, 'reason' => 'Repeated spam']);

        $resSuspend->assertOk()
            ->assertJsonPath('data.is_suspended', true);

        $this->assertTrue($user->fresh()->is_suspended);

        // Explicit unsuspend via payload
        $resUnsuspend = $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/users/{$user->id}/toggle-suspend", ['is_suspended' => false]);

        $resUnsuspend->assertOk()
            ->assertJsonPath('data.is_suspended', false);

        $this->assertFalse($user->fresh()->is_suspended);
    }

    public function test_admin_cannot_suspend_admin(): void
    {
        $anotherAdmin = User::factory()->create(['email' => 'admin2@gmail.com']);
        $anotherAdmin->assignRole($this->adminRole);

        $response = $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/users/{$anotherAdmin->id}/toggle-suspend");

        $response->assertForbidden()
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Admin accounts cannot be suspended.');
    }

    public function test_admin_can_fetch_user_management_overview(): void
    {
        $basicUser = User::factory()->create(['email' => 'basic1@test.com', 'is_verified' => true]);
        $basicUser->assignRole($this->userRole);
        UserProfile::create(['user_id' => $basicUser->id]);

        $suspendedUser = User::factory()->create(['email' => 'suspended1@test.com', 'is_suspended' => true]);
        $suspendedUser->assignRole($this->userRole);
        UserProfile::create(['user_id' => $suspendedUser->id]);

        $response = $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/overview');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('summary.total_users', 2)
            ->assertJsonPath('summary.basic_users', 2)
            ->assertJsonPath('summary.suspended_users', 1)
            ->assertJsonCount(2, 'recent_users');
    }

    public function test_suspended_user_cannot_login(): void
    {
        $user = User::factory()->create([
            'email' => 'blocked@example.com',
            'password' => bcrypt('password123'),
            'is_verified' => true,
            'is_suspended' => true,
            'suspension_reason' => 'Repeated harassment',
        ]);
        $user->assignRole($this->userRole);

        $response = $this->postJson('/api/login', [
            'email' => 'blocked@example.com',
            'password' => 'password123',
        ]);

        $response->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('suspension_reason', 'Repeated harassment')
            ->assertJsonPath('message', 'Your account has been suspended: Repeated harassment. Please contact support if you believe this is a mistake.');
    }

    private function member(array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($this->userRole);
        UserProfile::create(['user_id' => $user->id]);

        return $user;
    }

    public function test_suspending_requires_a_reason(): void
    {
        $user = $this->member();

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/users/{$user->id}/toggle-suspend", ['is_suspended' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');

        $this->assertFalse((bool) $user->refresh()->is_suspended);
    }

    public function test_account_pending_deletion_cannot_be_suspended(): void
    {
        $user = $this->member();
        $user->delete();

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/users/{$user->id}/toggle-suspend", ['is_suspended' => true, 'reason' => 'Repeated spam'])
            ->assertUnprocessable();

        $this->assertFalse((bool) $user->refresh()->is_suspended);
    }

    public function test_list_shows_accounts_pending_deletion_only_under_their_own_filter(): void
    {
        $active = $this->member(['email' => 'active@test.com']);
        $leaving = $this->member(['email' => 'leaving@test.com']);
        $leaving->delete();

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/users')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $active->id)
            ->assertJsonPath('summary.deletion_pending_users', 1);

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/users?status=deletion_pending')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $leaving->id)
            ->assertJsonPath('data.0.status', 'deletion_pending');
    }

    public function test_list_sorts_on_the_server_and_reports_activity(): void
    {
        $zed = $this->member(['first_name' => 'Zed', 'last_name' => 'Last']);
        $amy = $this->member(['first_name' => 'Amy', 'last_name' => 'First']);
        LoginActivity::create(['user_id' => $zed->id, 'token_id' => 'jti-zed', 'login_at' => now()->subHour(), 'is_active' => true]);
        UserReport::create(['reporter_id' => $amy->id, 'reported_user_id' => $zed->id, 'reason' => 'spam', 'status' => UserReport::STATUS_PENDING]);

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/users?sort=name_asc')
            ->assertOk()
            ->assertJsonPath('data.0.id', $amy->id)
            ->assertJsonPath('data.1.id', $zed->id);

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/users?sort=last_active')
            ->assertOk()
            ->assertJsonPath('data.0.id', $zed->id)
            ->assertJsonPath('data.0.open_reports_against', 1)
            ->assertJsonPath('data.1.last_active_at', null);
    }

    public function test_list_rejects_unknown_filters_and_oversized_pages(): void
    {
        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/users?sort=drop_table')
            ->assertUnprocessable();

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/users?per_page=5000')
            ->assertUnprocessable();
    }

    public function test_search_treats_wildcards_literally(): void
    {
        $this->member(['email' => 'someone@test.com']);

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/users?search=%25')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_admin_can_export_every_matching_user_as_csv(): void
    {
        $this->member(['first_name' => 'Csv', 'last_name' => 'Person', 'email' => 'csv@test.com']);
        $this->member(['first_name' => '=HYPERLINK("x")', 'last_name' => '', 'email' => 'formula@test.com']);

        $response = $this->actingAs($this->admin, 'api')
            ->get('/api/admin/user-manage/users/export?sort=oldest');

        $response->assertOk();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('csv@test.com', $csv);
        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'admin.users.exported']);
    }

    public function test_non_admin_cannot_export_users(): void
    {
        $this->actingAs($this->member(), 'api')
            ->getJson('/api/admin/user-manage/users/export')
            ->assertForbidden();
    }
}
