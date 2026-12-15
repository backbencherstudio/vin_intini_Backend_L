<?php

namespace Tests\Feature\Api;

use App\Enums\OtpType;
use App\Models\Otp;
use App\Models\User;
use App\Notifications\RecoveryOtpNotification;
use App\Services\Auth\ChallengeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class TwoFactorOtpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
    }

    public function test_user_can_request_and_confirm_recovery_email_otp(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'email' => 'primary@example.com',
            'password' => bcrypt('secret123'),
        ]);
        $user->assignRole('user');

        $response = $this->actingAs($user, 'api')
            ->postJson('/api/2fa/recovery-email/update', [
                'email' => 'recovery@example.com',
                'password' => 'secret123',
            ]);

        $response->assertOk()
            ->assertJsonPath('status', true);

        Notification::assertSentOnDemand(RecoveryOtpNotification::class);

        $otpRecord = Otp::where('user_id', $user->id)
            ->where('type', OtpType::RECOVERY_EMAIL->value)
            ->first();

        $this->assertNotNull($otpRecord);
        $this->assertEquals(OtpType::RECOVERY_EMAIL, $otpRecord->type);

        $confirmResponse = $this->actingAs($user, 'api')
            ->postJson('/api/2fa/recovery-email/confirm', [
                'otp' => (string) $otpRecord->otp,
            ]);

        $confirmResponse->assertOk()
            ->assertJsonPath('status', true);

        $user->refresh();
        $this->assertNotNull($user->recovery_email_verified_at);
        $this->assertDatabaseMissing('otps', [
            'user_id' => $user->id,
            'type' => OtpType::RECOVERY_EMAIL->value,
        ]);
    }

    public function test_recovery_steps_do_not_use_up_each_others_rate_limit(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'email' => 'limits@example.com',
            'recovery_email' => 'backup@example.com',
            'recovery_email_verified_at' => now(),
            'two_factor_confirmed_at' => now(),
        ]);
        $user->assignRole('user');
        $challengeToken = app(ChallengeService::class)->createChallenge($user, '2fa', 5);
        $payload = ['email' => $user->email, 'challenge_token' => $challengeToken];

        // What happened on live: two recovery-init calls, then one wrong recovery email.
        $this->postJson('/api/2fa/recovery-init', $payload);
        $this->postJson('/api/2fa/recovery-init', $payload);
        $this->postJson('/api/2fa/recovery-send-otp', [...$payload, 'recovery_email' => 'wrong@example.com'])->assertStatus(422);

        $this->postJson('/api/2fa/recovery-send-otp', [...$payload, 'recovery_email' => $user->recovery_email])->assertOk();

        // The route's own limit (3 a minute) still holds.
        $this->postJson('/api/2fa/recovery-send-otp', [...$payload, 'recovery_email' => $user->recovery_email])->assertOk();
        $this->postJson('/api/2fa/recovery-send-otp', [...$payload, 'recovery_email' => $user->recovery_email])->assertTooManyRequests();
    }

    public function test_user_can_receive_and_verify_recovery_otp(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'email' => 'account@example.com',
            'recovery_email' => 'backup@example.com',
            'recovery_email_verified_at' => now(),
            'two_factor_confirmed_at' => now(),
        ]);
        $user->assignRole('user');

        // Recovery is only reachable with the challenge that /login issues after the password check.
        $challengeToken = app(ChallengeService::class)->createChallenge($user, '2fa', 5);

        $sendResponse = $this->postJson('/api/2fa/recovery-send-otp', [
            'email' => $user->email,
            'recovery_email' => $user->recovery_email,
            'challenge_token' => $challengeToken,
        ]);

        $sendResponse->assertOk()
            ->assertJsonPath('status', true);

        Notification::assertSentOnDemand(RecoveryOtpNotification::class);

        $otpRecord = Otp::where('user_id', $user->id)
            ->where('type', OtpType::RECOVERY->value)
            ->first();

        $this->assertNotNull($otpRecord);
        $this->assertEquals(OtpType::RECOVERY, $otpRecord->type);

        $verifyResponse = $this->postJson('/api/2fa/recovery-verify', [
            'email' => $user->email,
            'otp' => (string) $otpRecord->otp,
            'challenge_token' => $challengeToken,
        ]);

        $verifyResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['token', 'user']);

        $this->assertDatabaseMissing('otps', [
            'user_id' => $user->id,
            'type' => OtpType::RECOVERY->value,
        ]);
    }

    public function test_user_can_resend_otp_for_unverified_recovery_email_and_confirm(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'email' => 'primary@example.com',
            'recovery_email' => 'recovery@example.com',
            'recovery_email_verified_at' => null,
        ]);
        $user->assignRole('user');

        Otp::create([
            'user_id' => $user->id,
            'type' => OtpType::RECOVERY_EMAIL->value,
            'otp' => 1111,
            'expires_at' => now()->subMinutes(10),
        ]);

        $resendResponse = $this->actingAs($user, 'api')
            ->postJson('/api/2fa/recovery-email/resend-otp');

        $resendResponse->assertOk()
            ->assertJsonPath('status', true);

        Notification::assertSentOnDemand(RecoveryOtpNotification::class);

        $newOtpRecord = Otp::where('user_id', $user->id)
            ->where('type', OtpType::RECOVERY_EMAIL->value)
            ->first();

        $this->assertNotNull($newOtpRecord);
        $this->assertTrue(now()->lt($newOtpRecord->expires_at));

        $confirmResponse = $this->actingAs($user, 'api')
            ->postJson('/api/2fa/recovery-email/confirm', [
                'otp' => (string) $newOtpRecord->otp,
            ]);

        $confirmResponse->assertOk()
            ->assertJsonPath('status', true);

        $user->refresh();
        $this->assertNotNull($user->recovery_email_verified_at);
    }

    public function test_cannot_resend_recovery_email_otp_if_already_verified(): void
    {
        $user = User::factory()->create([
            'email' => 'primary@example.com',
            'recovery_email' => 'recovery@example.com',
            'recovery_email_verified_at' => now(),
        ]);
        $user->assignRole('user');

        $response = $this->actingAs($user, 'api')
            ->postJson('/api/2fa/recovery-email/resend-otp');

        $response->assertStatus(400)
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', 'Recovery email is already verified.');
    }

    public function test_resend_recovery_email_otp_throttled_with_formatted_time(): void
    {
        $user = User::factory()->create([
            'email' => 'primary@example.com',
            'recovery_email' => 'recovery@example.com',
            'recovery_email_verified_at' => null,
        ]);
        $user->assignRole('user');

        Otp::create([
            'user_id' => $user->id,
            'type' => OtpType::RECOVERY_EMAIL->value,
            'otp' => 1234,
            'expires_at' => now()->addSeconds(145),
        ]);

        $response = $this->actingAs($user, 'api')
            ->postJson('/api/2fa/recovery-email/resend-otp');

        $response->assertStatus(429)
            ->assertJsonPath('status', false)
            ->assertJsonPath('message', 'Please wait 02:25 min before requesting a new code.');
    }
}
