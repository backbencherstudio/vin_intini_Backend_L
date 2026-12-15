<?php

namespace Tests\Feature\Api\Admin;

use App\Models\DeletedAccountLog;
use App\Models\Plan;
use App\Models\Publication;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Account\AccountPurgeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Regression tests for the user management QA findings. */
class UserManagementFixesTest extends TestCase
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

    public function test_closing_an_account_keeps_its_publications_and_restoring_shows_them_again(): void
    {
        $member = $this->member();
        $kept = Publication::factory()->create(['creator_id' => $member->id, 'industry_id' => null]);

        $member->delete();
        $this->assertNotSoftDeleted('publications', ['id' => $kept->id]);

        // Accounts closed under the old rule had their publications soft deleted with them.
        $legacy = Publication::factory()->create(['creator_id' => $member->id, 'industry_id' => null]);
        $legacy->forceFill(['deleted_at' => $member->deleted_at])->saveQuietly();
        $removedByMember = Publication::factory()->create(['creator_id' => $member->id, 'industry_id' => null]);
        $removedByMember->forceFill(['deleted_at' => now()->subWeek()])->saveQuietly();

        $member->restore();

        $this->assertNotSoftDeleted('publications', ['id' => $legacy->id]);
        $this->assertSoftDeleted('publications', ['id' => $removedByMember->id]);
    }

    public function test_a_failed_signup_removal_changes_nothing(): void
    {
        $signup = $this->member([], onboarded: false);
        $this->mock(AccountPurgeService::class)->shouldReceive('purge')->andThrow(new \RuntimeException('Stripe is down'));

        $this->actingAs($this->admin, 'api')
            ->deleteJson("/api/admin/user-manage/users/{$signup->id}/incomplete-signup", ['reason' => 'Fake sign-up'])
            ->assertStatus(503);

        $this->assertNotSoftDeleted('users', ['id' => $signup->id]);
        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/users?status=incomplete')
            ->assertJsonPath('data.0.id', $signup->id);
    }

    public function test_every_closed_account_is_a_deletion_request_and_the_counts_agree(): void
    {
        $logged = $this->member(['first_name' => 'Logged']);
        DeletedAccountLog::create([
            'user_id' => $logged->id, 'user_name' => 'Logged', 'user_email' => $logged->email, 'reason' => 'Too many emails',
            'requested_at' => now()->subDays(2), 'permanent_delete_at' => now()->addDays(28),
        ]);
        $logged->delete();

        // Closed without a request log (older flow): still listed, with the date worked out.
        $unlogged = $this->member(['first_name' => 'Unlogged']);
        $unlogged->delete();
        DB::table('users')->where('id', $unlogged->id)->update(['deleted_at' => now()->subDays(40)]);

        $summary = $this->actingAs($this->admin, 'api')->getJson('/api/admin/user-manage/overview')->json('summary');
        $this->assertSame(2, $summary['deletion_pending_users']);
        $this->assertSame(2, $summary['pending_leaves']);

        $response = $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/leave-request')
            ->assertOk()
            ->assertJsonPath('total_request', 2)
            ->assertJsonPath('overdue_count', 1)
            ->assertJsonCount(2, 'data')
            // Soonest first: the overdue account leads.
            ->assertJsonPath('data.0.user_id', $unlogged->id)
            ->assertJsonPath('data.0.reason', null)
            ->assertJsonPath('data.0.days_left', -10)
            ->assertJsonPath('data.1.reason', 'Too many emails')
            ->assertJsonPath('data.1.days_left', 28);
        $this->assertNotNull($response->json('data.0.permanently_delete'));

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/users?status=deletion_pending')
            ->assertJsonPath('pagination.total', 2);
        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/leave-request?search=Unlogged')
            ->assertJsonCount(1, 'data');
    }

    public function test_times_are_shown_in_the_admins_time_zone(): void
    {
        $member = $this->member();
        $member->forceFill(['is_suspended' => true, 'suspended_at' => '2026-12-10 20:30:00'])->save();

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/users/{$member->id}", ['X-Timezone' => 'Asia/Dhaka'])
            ->assertJsonPath('data.suspended_at', '11 Dec 2026, 02:30 AM');

        // An unknown zone falls back to the app zone instead of failing.
        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/users/{$member->id}", ['X-Timezone' => 'Mars/Base'])
            ->assertJsonPath('data.suspended_at', '10 Dec 2026, 08:30 PM');
    }

    public function test_a_lapsed_plan_is_not_shown_as_the_members_plan(): void
    {
        $member = $this->member();
        $plan = Plan::query()->create([
            'name' => 'Premium Monthly', 'plan_type' => 'premium', 'billing_rate' => 10, 'billing_cycle' => 'monthly', 'features' => '[]',
        ]);
        Subscription::query()->create([
            'user_id' => $member->id, 'plan_id' => $plan->id, 'status' => 'canceled', 'current_period_end' => now()->subDay(),
        ]);

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/users')
            ->assertJsonPath('data.0.tier', 'basic')
            ->assertJsonPath('data.0.plan', null);
    }

    public function test_the_export_says_how_many_rows_matched(): void
    {
        $this->member();
        $this->member();

        $response = $this->actingAs($this->admin, 'api')->get('/api/admin/user-manage/users/export');

        $response->assertOk();
        $this->assertSame('2', $response->headers->get('X-Export-Total'));
        $this->assertSame('10000', $response->headers->get('X-Export-Limit'));
    }
}
