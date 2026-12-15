<?php

namespace Tests\Feature\Api\Admin;

use App\Enums\PlanType;
use App\Models\DeletedAccountLog;
use App\Models\LoginActivity;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserProfile;
use App\Notifications\OnboardingReminderNotification;
use App\Services\Account\AccountClosureBillingService;
use App\Services\Account\AccountPurgeService;
use App\Services\Billing\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Mockery\MockInterface;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AccountLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Role $userRole;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $adminRole = Role::create(['name' => 'admin', 'guard_name' => 'api']);
        $this->userRole = Role::create(['name' => 'user', 'guard_name' => 'api']);

        $this->admin = User::factory()->create(['email' => 'admin@gmail.com']);
        $this->admin->assignRole($adminRole);
    }

    private function member(array $attributes = [], bool $onboarded = true): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($this->userRole);
        if ($onboarded) {
            UserProfile::create(['user_id' => $user->id]);
        }

        return $user;
    }

    /**
     * Close an account the way the member does, with the request logged $daysAgo days ago.
     */
    private function closeAccount(User $user, int $daysAgo): void
    {
        DeletedAccountLog::create([
            'user_id' => $user->id,
            'user_name' => $user->first_name.' '.$user->last_name,
            'user_email' => $user->email,
            'reason' => 'Leaving',
            'requested_at' => now()->subDays($daysAgo),
            'permanent_delete_at' => now()->subDays($daysAgo)->addDays(AccountPurgeService::GRACE_DAYS),
        ]);
        $user->delete();
    }

    public function test_purge_removes_personal_data_but_keeps_what_others_rely_on(): void
    {
        $leaver = $this->member(['first_name' => 'Lea', 'last_name' => 'Ver', 'email' => 'lea@test.com', 'username' => 'lea']);
        $friend = $this->member();
        $groupMember = $this->member();

        $postId = DB::table('posts')->insertGetId(['user_id' => $leaver->id, 'description' => 'My post', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('connections')->insert(['sender_id' => $leaver->id, 'receiver_id' => $friend->id, 'status' => 'accepted', 'created_at' => now(), 'updated_at' => now()]);
        $conversationId = DB::table('conversations')->insertGetId(['user_id_1' => $leaver->id, 'user_id_2' => $friend->id, 'created_at' => now(), 'updated_at' => now()]);
        $messageId = DB::table('messages')->insertGetId(['conversation_id' => $conversationId, 'sender_id' => $leaver->id, 'message' => 'Hello', 'created_at' => now(), 'updated_at' => now()]);
        $transactionId = DB::table('transactions')->insertGetId(['user_id' => $leaver->id, 'created_at' => now(), 'updated_at' => now()]);
        $groupId = DB::table('groups')->insertGetId([
            'creator_id' => $leaver->id, 'name' => 'Clinicians', 'slug' => 'clinicians', 'description' => 'A group',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('group_users')->insert([
            ['group_id' => $groupId, 'user_id' => $leaver->id, 'role' => 'admin', 'created_at' => now(), 'updated_at' => now()],
            ['group_id' => $groupId, 'user_id' => $groupMember->id, 'role' => 'member', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->closeAccount($leaver, 31);

        $this->artisan('accounts:purge-closed')->assertSuccessful();

        $leaver = User::withTrashed()->find($leaver->id);
        $this->assertNotNull($leaver->purged_at);
        $this->assertSame('Mind Unite', $leaver->first_name);
        $this->assertSame('Member', $leaver->last_name);
        $this->assertNull($leaver->username);
        $this->assertSame("deleted-{$leaver->id}@deleted.invalid", $leaver->email);

        // Removed: what the member published and who they were connected to.
        $this->assertDatabaseMissing('posts', ['id' => $postId]);
        $this->assertDatabaseMissing('user_profiles', ['user_id' => $leaver->id]);
        $this->assertDatabaseMissing('connections', ['sender_id' => $leaver->id]);
        $this->assertDatabaseMissing('deleted_account_logs', ['user_id' => $leaver->id]);

        // Kept: the other person's conversation, financial records, and the group.
        $this->assertDatabaseHas('messages', ['id' => $messageId]);
        $this->assertDatabaseHas('conversations', ['id' => $conversationId]);
        $this->assertDatabaseHas('transactions', ['id' => $transactionId]);
        // The group lives on, held by the platform until an admin picks a new owner.
        $this->assertDatabaseHas('groups', ['id' => $groupId, 'creator_id' => $this->admin->id]);
        $this->assertDatabaseHas('group_users', ['group_id' => $groupId, 'user_id' => $groupMember->id, 'role' => 'member']);
        $this->assertDatabaseHas('content_ownership_transfers', [
            'ownable_type' => 'group', 'ownable_id' => $groupId, 'from_name' => 'Lea Ver', 'reason' => 'account_deleted',
        ]);
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'account.purged']);

        // The address is free again: the person can sign up anew.
        $this->assertFalse(User::withTrashed()->where('email', 'lea@test.com')->exists());
    }

    public function test_purge_only_touches_accounts_past_their_grace_period(): void
    {
        $recent = $this->member();
        $this->closeAccount($recent, 5);
        $live = $this->member();

        $this->artisan('accounts:purge-closed')->assertSuccessful();

        $this->assertNull(User::withTrashed()->find($recent->id)->purged_at);
        $this->assertNull($live->fresh()->purged_at);
        $this->assertDatabaseHas('user_profiles', ['user_id' => $live->id]);
    }

    public function test_dry_run_changes_nothing(): void
    {
        $due = $this->member();
        $this->closeAccount($due, 40);

        $this->artisan('accounts:purge-closed', ['--dry-run' => true])
            ->expectsOutputToContain('1 closed account(s) are due')
            ->assertSuccessful();

        $this->assertNull(User::withTrashed()->find($due->id)->purged_at);
    }

    public function test_purge_refuses_a_live_account(): void
    {
        $this->expectException(RuntimeException::class);

        app(AccountPurgeService::class)->purge($this->member(), 'test');
    }

    public function test_purge_is_postponed_while_a_stripe_renewal_cannot_be_stopped(): void
    {
        $leaver = $this->member();
        $plan = Plan::create([
            'name' => 'Premium', 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'plan_type' => PlanType::PREMIUM, 'features' => [],
        ]);
        Subscription::create([
            'user_id' => $leaver->id, 'plan_id' => $plan->id, 'status' => 'active', 'platform' => 'stripe',
            'provider_subscription_id' => 'sub_123', 'cancel_at_period_end' => false, 'current_period_end' => now()->addMonth(),
        ]);
        $this->closeAccount($leaver, 31);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('cancelSubscription')->andThrow(new \Exception('Stripe is down'));
        });

        $this->artisan('accounts:purge-closed')->assertFailed();

        $this->assertNull(User::withTrashed()->find($leaver->id)->purged_at);
        $this->assertDatabaseHas('user_profiles', ['user_id' => $leaver->id]);
    }

    public function test_closing_an_account_stops_stripe_renewal(): void
    {
        $member = $this->member(['password' => 'secret-password']);
        $plan = Plan::create([
            'name' => 'Premium', 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'plan_type' => PlanType::PREMIUM, 'features' => [],
        ]);
        $subscription = Subscription::create([
            'user_id' => $member->id, 'plan_id' => $plan->id, 'status' => 'active', 'platform' => 'stripe',
            'provider_subscription_id' => 'sub_456', 'cancel_at_period_end' => false, 'current_period_end' => now()->addMonth(),
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('cancelSubscription')->once()->with('sub_456', true);
        });

        $token = auth('api')->login($member);
        // A sensitive action: only allowed from a trusted session.
        LoginActivity::create([
            'user_id' => $member->id,
            'token_id' => auth('api')->setToken($token)->getPayload()->get('jti'),
            'login_at' => now(),
            'is_active' => true,
            'is_trusted' => true,
        ]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/account/delete-request', ['reason' => 'Leaving', 'password' => 'secret-password'])
            ->assertOk();

        $this->assertTrue((bool) $subscription->fresh()->cancel_at_period_end);
    }

    public function test_closing_an_account_with_an_unpaid_renewal_ends_it_so_stripe_stops_retrying_the_card(): void
    {
        $member = $this->member();
        $plan = Plan::create([
            'name' => 'Premium', 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'plan_type' => PlanType::PREMIUM, 'features' => [],
        ]);
        $pastDue = Subscription::create([
            'user_id' => $member->id, 'plan_id' => $plan->id, 'status' => 'past_due', 'platform' => 'stripe',
            'provider_subscription_id' => 'sub_past_due', 'cancel_at_period_end' => false, 'current_period_end' => now()->subDay(),
        ]);
        // Already set to cancel: Stripe still retries its open invoice.
        $canceling = Subscription::create([
            'user_id' => $member->id, 'plan_id' => $plan->id, 'status' => 'unpaid', 'platform' => 'stripe',
            'provider_subscription_id' => 'sub_unpaid', 'cancel_at_period_end' => true, 'current_period_end' => now()->subDays(5),
        ]);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('endUnpaidSubscription')->once()->with('sub_past_due');
            $mock->shouldReceive('endUnpaidSubscription')->once()->with('sub_unpaid');
            $mock->shouldNotReceive('cancelSubscription');
        });

        $this->assertSame(2, app(AccountClosureBillingService::class)->stopRenewals($member));

        foreach ([$pastDue, $canceling] as $subscription) {
            $this->assertSame('canceled', $subscription->fresh()->status);
            $this->assertNotNull($subscription->fresh()->ends_at);
        }
    }

    public function test_purge_is_postponed_while_an_unpaid_renewal_cannot_be_ended(): void
    {
        $leaver = $this->member();
        $plan = Plan::create([
            'name' => 'Premium', 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'plan_type' => PlanType::PREMIUM, 'features' => [],
        ]);
        Subscription::create([
            'user_id' => $leaver->id, 'plan_id' => $plan->id, 'status' => 'past_due', 'platform' => 'stripe',
            'provider_subscription_id' => 'sub_789', 'cancel_at_period_end' => true, 'current_period_end' => now()->subDay(),
        ]);
        $this->closeAccount($leaver, 31);

        $this->mock(StripeService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('endUnpaidSubscription')->andThrow(new \Exception('Stripe is down'));
        });

        $this->artisan('accounts:purge-closed')->assertFailed();

        $this->assertNull(User::withTrashed()->find($leaver->id)->purged_at);
    }

    public function test_admin_sees_incomplete_signups_separately(): void
    {
        $onboarded = $this->member();
        $incomplete = $this->member(['email' => 'halfway@test.com'], onboarded: false);

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/users')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $onboarded->id)
            ->assertJsonPath('summary.incomplete_users', 1);

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/users?status=incomplete')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $incomplete->id)
            ->assertJsonPath('data.0.status', 'incomplete')
            ->assertJsonPath('data.0.onboarding_complete', false)
            ->assertJsonPath('data.0.signup_method', 'email');

        // A plan tab left in the URL must not hide them: they have no plan yet.
        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/users?status=incomplete&type=basic')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $incomplete->id);
    }

    public function test_admin_can_remind_an_incomplete_signup_once_a_day(): void
    {
        Notification::fake();
        $incomplete = $this->member(['is_verified' => true], onboarded: false);

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/users/{$incomplete->id}/onboarding-reminder")
            ->assertOk();

        Notification::assertSentTo($incomplete, OnboardingReminderNotification::class, fn ($n) => $n->emailVerified === true);

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/users/{$incomplete->id}/onboarding-reminder")
            ->assertStatus(429);

        Notification::assertSentToTimes($incomplete, OnboardingReminderNotification::class, 1);
    }

    public function test_reminder_and_removal_are_refused_for_onboarded_members(): void
    {
        Notification::fake();
        $member = $this->member();

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/users/{$member->id}/onboarding-reminder")
            ->assertUnprocessable();

        $this->actingAs($this->admin, 'api')
            ->deleteJson("/api/admin/user-manage/users/{$member->id}/incomplete-signup", ['reason' => 'Fake account'])
            ->assertUnprocessable();

        $this->assertNull($member->fresh()->deleted_at);
        Notification::assertNothingSent();
    }

    public function test_admin_can_remove_an_incomplete_signup_with_a_reason(): void
    {
        $incomplete = $this->member(['email' => 'spam@test.com'], onboarded: false);

        $this->actingAs($this->admin, 'api')
            ->deleteJson("/api/admin/user-manage/users/{$incomplete->id}/incomplete-signup")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');

        $this->actingAs($this->admin, 'api')
            ->deleteJson("/api/admin/user-manage/users/{$incomplete->id}/incomplete-signup", ['reason' => 'Spam sign-up'])
            ->assertOk();

        $removed = User::withTrashed()->find($incomplete->id);
        $this->assertNotNull($removed->purged_at);
        $this->assertFalse(User::withTrashed()->where('email', 'spam@test.com')->exists());
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'admin.user.incomplete_signup_removed']);
    }

    public function test_deletion_requests_only_list_accounts_still_in_their_grace_period(): void
    {
        $leaving = $this->member(['email' => 'leaving@test.com']);
        $this->closeAccount($leaving, 3);
        DeletedAccountLog::create([
            'user_id' => 999999, 'user_name' => 'Ghost', 'user_email' => 'ghost@test.com', 'reason' => 'x',
            'requested_at' => now()->subDays(60), 'permanent_delete_at' => now()->subDays(30),
        ]);

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/leave-request')
            ->assertOk()
            ->assertJsonPath('total_request', 1)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'leaving@test.com');

        $this->artisan('accounts:purge-closed')->assertSuccessful();
        $this->assertDatabaseMissing('deleted_account_logs', ['user_id' => 999999]);
        $this->assertDatabaseHas('deleted_account_logs', ['user_id' => $leaving->id]);
    }
}
