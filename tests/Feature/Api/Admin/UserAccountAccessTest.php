<?php

namespace Tests\Feature\Api\Admin;

use App\Models\EmailChangeRequest;
use App\Models\LoginActivity;
use App\Models\RefreshToken;
use App\Models\User;
use App\Models\UserProfile;
use App\Notifications\AdminAccountAlertNotification;
use App\Notifications\AdminPasswordResetNotification;
use App\Notifications\EmailChangeConfirmNotification;
use App\Notifications\EmailChangeNoticeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class UserAccountAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $adminRole = Role::create(['name' => 'admin', 'guard_name' => 'api']);
        $userRole = Role::create(['name' => 'user', 'guard_name' => 'api']);

        $this->admin = User::factory()->create(['email' => 'admin@gmail.com']);
        $this->admin->assignRole($adminRole);

        $this->member = User::factory()->create([
            'email' => 'member@example.com',
            'password' => Hash::make('old-password1'),
            'has_password' => true,
        ]);
        $this->member->assignRole($userRole);
        UserProfile::create(['user_id' => $this->member->id]);
    }

    private function admin(): static
    {
        return $this->actingAs($this->admin, 'api');
    }

    private function activeSession(User $user, string $jti): LoginActivity
    {
        return LoginActivity::create([
            'user_id' => $user->id,
            'token_id' => $jti,
            'is_active' => true,
            'status' => 'Successful',
            'login_at' => now(),
        ]);
    }

    public function test_reset_link_is_emailed_and_lets_the_member_choose_a_password(): void
    {
        $this->admin()->postJson("/api/admin/user-manage/users/{$this->member->id}/password-reset")
            ->assertOk()->assertJsonPath('success', true);

        $url = null;
        Notification::assertSentTo($this->member, AdminPasswordResetNotification::class, function ($n) use (&$url) {
            $url = $n->resetUrl;

            return $n->validMinutes === 60;
        });
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('member@example.com', $query['email']);

        // The link outlives the 15 minutes a typed code gets.
        $this->travel(40)->minutes();

        $this->postJson('/api/password-reset', [
            'email' => $query['email'],
            'reset_token' => $query['token'],
            'new_password' => 'brand-new-pass1',
            'new_password_confirmation' => 'brand-new-pass1',
        ])->assertOk();

        $this->assertTrue(Hash::check('brand-new-pass1', $this->member->fresh()->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'member@example.com']);
    }

    public function test_reset_link_expires_after_an_hour(): void
    {
        $this->admin()->postJson("/api/admin/user-manage/users/{$this->member->id}/password-reset")->assertOk();
        $url = null;
        Notification::assertSentTo($this->member, AdminPasswordResetNotification::class, function ($n) use (&$url) {
            $url = $n->resetUrl;

            return true;
        });
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->travel(61)->minutes();

        $this->postJson('/api/password-reset', [
            'email' => $query['email'],
            'reset_token' => $query['token'],
            'new_password' => 'brand-new-pass1',
            'new_password_confirmation' => 'brand-new-pass1',
        ])->assertStatus(400);
        $this->assertTrue(Hash::check('old-password1', $this->member->fresh()->password));
    }

    public function test_reset_link_has_a_cooldown_and_can_sign_out_everywhere(): void
    {
        $this->activeSession($this->member, 'jti-a');

        $this->admin()->postJson("/api/admin/user-manage/users/{$this->member->id}/password-reset", ['sign_out_everywhere' => true])
            ->assertOk()->assertJsonPath('data.signed_out_sessions', 1);
        $this->assertTrue(Cache::has('revoked_jti:jti-a'));

        $this->admin()->postJson("/api/admin/user-manage/users/{$this->member->id}/password-reset")->assertStatus(429);
        Notification::assertSentToTimes($this->member, AdminPasswordResetNotification::class, 1);
    }

    public function test_typed_code_tokens_still_expire_after_fifteen_minutes(): void
    {
        DB::table('password_reset_tokens')->insert([
            'email' => 'member@example.com',
            'token' => Hash::make('typed-code-token'),
            'created_at' => now()->subMinutes(16),
        ]);

        $this->postJson('/api/password-reset', [
            'email' => 'member@example.com',
            'reset_token' => 'typed-code-token',
            'new_password' => 'brand-new-pass1',
            'new_password_confirmation' => 'brand-new-pass1',
        ])->assertStatus(400);
    }

    public function test_sign_out_everywhere_ends_every_session(): void
    {
        $this->activeSession($this->member, 'jti-1');
        $this->activeSession($this->member, 'jti-2');
        $other = $this->activeSession($this->admin, 'jti-admin');

        $this->admin()->postJson("/api/admin/user-manage/users/{$this->member->id}/sign-out-everywhere")
            ->assertOk()->assertJsonPath('data.signed_out_sessions', 2);

        $this->assertSame(0, LoginActivity::where('user_id', $this->member->id)->where('is_active', true)->count());
        $this->assertTrue(Cache::has('revoked_jti:jti-1'));
        $this->assertTrue(Cache::has('revoked_jti:jti-2'));
        $this->assertTrue($other->fresh()->is_active);
        $this->assertSame(0, RefreshToken::where('user_id', $this->member->id)->whereNull('revoked_at')->count());
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'admin.user.signed_out_everywhere']);
    }

    public function test_admin_accounts_are_off_limits(): void
    {
        $otherAdmin = User::factory()->create();
        $otherAdmin->assignRole('admin');

        $this->admin()->postJson("/api/admin/user-manage/users/{$otherAdmin->id}/password-reset")->assertForbidden();
        $this->admin()->postJson("/api/admin/user-manage/users/{$otherAdmin->id}/sign-out-everywhere")->assertForbidden();
        $this->admin()->postJson("/api/admin/user-manage/users/{$otherAdmin->id}/email-change", [
            'email' => 'x@example.com', 'reason' => 'Lost access to inbox',
        ])->assertForbidden();
    }

    public function test_members_cannot_use_the_admin_tools(): void
    {
        $this->actingAs($this->member, 'api')
            ->postJson("/api/admin/user-manage/users/{$this->member->id}/sign-out-everywhere")
            ->assertForbidden();
    }

    public function test_email_change_waits_for_the_new_address_to_confirm(): void
    {
        $this->activeSession($this->member, 'jti-old');

        $this->admin()->postJson("/api/admin/user-manage/users/{$this->member->id}/email-change", [
            'email' => '  New.Address@Example.com ',
            'reason' => 'Member lost access to their old inbox',
        ])->assertOk()->assertJsonPath('data.pending_email_change.new_email', 'new.address@example.com');

        // Nothing changed yet; the old address was told.
        $this->assertSame('member@example.com', $this->member->fresh()->email);
        Notification::assertSentTo($this->member, EmailChangeNoticeNotification::class,
            fn ($n) => $n->stage === EmailChangeNoticeNotification::STARTED);

        $url = null;
        Notification::assertSentOnDemand(EmailChangeConfirmNotification::class, function ($n, $channels, AnonymousNotifiable $to) use (&$url) {
            $url = $n->confirmUrl;

            return $to->routes['mail'] === 'new.address@example.com';
        });
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->admin()->getJson("/api/admin/user-manage/users/{$this->member->id}")
            ->assertJsonPath('data.pending_email_change.new_email', 'new.address@example.com');

        $this->postJson('/api/account/email-change/confirm', ['token' => $query['token']])
            ->assertOk()->assertJsonPath('data.email', 'new.address@example.com');

        $fresh = $this->member->fresh();
        $this->assertSame('new.address@example.com', $fresh->email);
        $this->assertNotNull($fresh->email_verified_at);
        $this->assertTrue(Cache::has('revoked_jti:jti-old'));
        Notification::assertSentOnDemand(EmailChangeNoticeNotification::class,
            fn ($n, $c, AnonymousNotifiable $to) => $n->stage === EmailChangeNoticeNotification::COMPLETED
                && $to->routes['mail'] === 'member@example.com');

        // The admin team gets a bell alert pointing at the member.
        Notification::assertSentTo($this->admin, AdminAccountAlertNotification::class, function ($n) {
            $data = $n->toArray($this->admin);

            return $data['audience'] === 'admin'
                && $data['alert_kind'] === 'account'
                && $data['old_email'] === 'member@example.com'
                && $data['new_email'] === 'new.address@example.com'
                && $data['action_url'] === "/dashboard/user-management/users/{$this->member->id}";
        });
        Notification::assertNotSentTo($this->member, AdminAccountAlertNotification::class);

        // The link works once.
        $this->postJson('/api/account/email-change/confirm', ['token' => $query['token']])->assertStatus(409);

        // The member signs in with the new address.
        $this->postJson('/api/login', ['email' => 'new.address@example.com', 'password' => 'old-password1'])
            ->assertJsonMissing(['message' => 'Invalid credentials']);
    }

    public function test_email_change_rejects_an_address_in_use(): void
    {
        User::factory()->create(['email' => 'taken@example.com']);

        $this->admin()->postJson("/api/admin/user-manage/users/{$this->member->id}/email-change", [
            'email' => 'TAKEN@example.com', 'reason' => 'Member asked',
        ])->assertStatus(422)->assertJsonValidationErrors('email');

        $this->admin()->postJson("/api/admin/user-manage/users/{$this->member->id}/email-change", [
            'email' => 'member@example.com', 'reason' => 'Member asked',
        ])->assertStatus(422);

        $this->admin()->postJson("/api/admin/user-manage/users/{$this->member->id}/email-change", [
            'email' => 'fresh@example.com',
        ])->assertStatus(422)->assertJsonValidationErrors('reason');
    }

    public function test_cancelled_or_expired_links_do_nothing(): void
    {
        $this->admin()->postJson("/api/admin/user-manage/users/{$this->member->id}/email-change", [
            'email' => 'next@example.com', 'reason' => 'Member asked',
        ])->assertOk();
        $url = null;
        Notification::assertSentOnDemand(EmailChangeConfirmNotification::class, function ($n) use (&$url) {
            $url = $n->confirmUrl;

            return true;
        });
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->admin()->deleteJson("/api/admin/user-manage/users/{$this->member->id}/email-change")->assertOk();
        $this->postJson('/api/account/email-change/confirm', ['token' => $query['token']])->assertStatus(410);
        $this->assertSame('member@example.com', $this->member->fresh()->email);

        $this->admin()->deleteJson("/api/admin/user-manage/users/{$this->member->id}/email-change")->assertNotFound();

        EmailChangeRequest::create([
            'user_id' => $this->member->id,
            'old_email' => 'member@example.com',
            'new_email' => 'late@example.com',
            'token_hash' => EmailChangeRequest::hashToken(str_repeat('a', 64)),
            'expires_at' => now()->subMinute(),
        ]);
        $this->postJson('/api/account/email-change/confirm', ['token' => str_repeat('a', 64)])->assertStatus(410);
        $this->postJson('/api/account/email-change/confirm', ['token' => str_repeat('b', 64)])->assertStatus(410);
    }

    public function test_a_newer_request_replaces_the_older_link(): void
    {
        $this->admin()->postJson("/api/admin/user-manage/users/{$this->member->id}/email-change", [
            'email' => 'first@example.com', 'reason' => 'Member asked',
        ])->assertOk();
        Cache::forget("admin:email-change:{$this->member->id}");
        $this->admin()->postJson("/api/admin/user-manage/users/{$this->member->id}/email-change", [
            'email' => 'second@example.com', 'reason' => 'Typo in the first one',
        ])->assertOk();

        $this->assertSame(1, EmailChangeRequest::pending()->where('user_id', $this->member->id)->count());
        $this->assertSame('second@example.com', EmailChangeRequest::pending()->first()->new_email);
    }
}
