<?php

namespace Tests\Feature\Api;

use App\Enums\OtpType;
use App\Http\Middleware\ThrottleRequestsPerRoute;
use App\Models\Otp;
use App\Models\User;
use App\Notifications\RecoveryOtpNotification;
use App\Services\Auth\ChallengeService;
use App\Services\Auth\OtpAttemptGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class TwoFactorRecoverySecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
    }

    private function makeTwoFactorUser(array $attributes = []): User
    {
        $user = User::factory()->create(array_merge([
            'email' => 'member@example.com',
            'password' => Hash::make('Secret123'),
            'is_verified' => true,
            'recovery_email' => 'backup@example.com',
            'recovery_email_verified_at' => now(),
            'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
            'two_factor_confirmed_at' => now(),
        ], $attributes));
        $user->assignRole('user');

        return $user;
    }

    private function storeRecoveryOtp(User $user, string $otp = '4321'): void
    {
        Otp::updateOrCreate(
            ['user_id' => $user->id, 'type' => OtpType::RECOVERY->value],
            ['otp' => $otp, 'expires_at' => now()->addMinutes(10), 'verified_at' => null],
        );
    }

    public function test_recovery_steps_require_a_challenge_token(): void
    {
        Notification::fake();
        $user = $this->makeTwoFactorUser();
        $this->storeRecoveryOtp($user);

        $this->postJson('/api/2fa/recovery-init', ['email' => $user->email])
            ->assertStatus(422)
            ->assertJsonValidationErrors('challenge_token');

        $this->postJson('/api/2fa/recovery-send-otp', [
            'email' => $user->email,
            'recovery_email' => $user->recovery_email,
        ])->assertStatus(422)->assertJsonValidationErrors('challenge_token');

        $this->postJson('/api/2fa/recovery-verify', [
            'email' => $user->email,
            'otp' => '4321',
        ])->assertStatus(422)->assertJsonValidationErrors('challenge_token');

        $this->postJson('/api/2fa/recovery/resend-otp', ['email' => $user->email])
            ->assertStatus(422)
            ->assertJsonValidationErrors('challenge_token');

        Notification::assertNothingSent();
    }

    public function test_recovery_verify_with_only_the_email_and_correct_otp_does_not_issue_a_session(): void
    {
        $user = $this->makeTwoFactorUser();
        $this->storeRecoveryOtp($user);

        $this->postJson('/api/2fa/recovery-verify', [
            'email' => $user->email,
            'otp' => '4321',
            'challenge_token' => 'forged-token',
        ])->assertStatus(403)->assertJsonMissingPath('token');

        $this->assertDatabaseHas('otps', ['user_id' => $user->id, 'type' => OtpType::RECOVERY->value]);
    }

    public function test_recovery_rejects_a_challenge_token_issued_to_another_user(): void
    {
        $victim = $this->makeTwoFactorUser();
        $attacker = $this->makeTwoFactorUser(['email' => 'attacker@example.com']);
        $this->storeRecoveryOtp($victim);

        $attackerChallenge = app(ChallengeService::class)->createChallenge($attacker, '2fa', 5);

        $this->postJson('/api/2fa/recovery-verify', [
            'email' => $victim->email,
            'otp' => '4321',
            'challenge_token' => $attackerChallenge,
        ])->assertStatus(403)->assertJsonMissingPath('token');
    }

    public function test_recovery_requires_two_factor_to_be_enabled(): void
    {
        $user = $this->makeTwoFactorUser(['two_factor_confirmed_at' => null]);
        $this->storeRecoveryOtp($user);
        $challenge = app(ChallengeService::class)->createChallenge($user, '2fa', 5);

        $this->postJson('/api/2fa/recovery-verify', [
            'email' => $user->email,
            'otp' => '4321',
            'challenge_token' => $challenge,
        ])->assertStatus(403)->assertJsonMissingPath('token');
    }

    public function test_recovery_verify_rejects_a_suspended_account(): void
    {
        $user = $this->makeTwoFactorUser(['is_suspended' => true]);
        $this->storeRecoveryOtp($user);
        $challenge = app(ChallengeService::class)->createChallenge($user, '2fa', 5);

        $this->postJson('/api/2fa/recovery-verify', [
            'email' => $user->email,
            'otp' => '4321',
            'challenge_token' => $challenge,
        ])->assertStatus(403)->assertJsonMissingPath('token');
    }

    public function test_full_recovery_flow_with_login_challenge_issues_session_and_consumes_challenge(): void
    {
        Notification::fake();
        $user = $this->makeTwoFactorUser();

        $login = $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'Secret123',
        ])->assertOk()->assertJsonPath('status', '2fa_required');
        $challenge = $login->json('challenge_token');

        $this->postJson('/api/2fa/recovery-init', [
            'email' => $user->email,
            'challenge_token' => $challenge,
        ])->assertOk()->assertJsonPath('status', true);

        $this->postJson('/api/2fa/recovery-send-otp', [
            'email' => $user->email,
            'recovery_email' => $user->recovery_email,
            'challenge_token' => $challenge,
        ])->assertOk()->assertJsonPath('status', true);

        Notification::assertSentOnDemand(RecoveryOtpNotification::class);
        $otp = (string) Otp::where('user_id', $user->id)->where('type', OtpType::RECOVERY->value)->value('otp');

        $this->postJson('/api/2fa/recovery-verify', [
            'email' => $user->email,
            'otp' => $otp,
            'challenge_token' => $challenge,
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure(['token', 'user']);

        $this->assertFalse(app(ChallengeService::class)->verifyChallenge($challenge, $user, '2fa'));

        // The consumed challenge cannot start another recovery.
        $this->postJson('/api/2fa/recovery/resend-otp', [
            'email' => $user->email,
            'challenge_token' => $challenge,
        ])->assertStatus(403);
    }

    public function test_recovery_verify_locks_the_email_after_the_failure_budget_even_across_new_codes(): void
    {
        $this->withoutMiddleware(ThrottleRequestsPerRoute::class);
        $user = $this->makeTwoFactorUser();
        $challenge = app(ChallengeService::class)->createChallenge($user, '2fa', 15);

        for ($i = 0; $i < OtpAttemptGuard::MAX_FAILURES_PER_HOUR; $i++) {
            // A fresh code before every guess must not reset the per-email budget.
            $this->storeRecoveryOtp($user, '4321');

            $response = $this->postJson('/api/2fa/recovery-verify', [
                'email' => $user->email,
                'otp' => '0000',
                'challenge_token' => $challenge,
            ]);
            $this->assertContains($response->status(), [422, 429]);
        }

        $this->storeRecoveryOtp($user, '4321');

        $this->postJson('/api/2fa/recovery-verify', [
            'email' => $user->email,
            'otp' => '4321',
            'challenge_token' => $challenge,
        ])->assertStatus(429)
            ->assertJsonPath('message', app(OtpAttemptGuard::class)->lockedMessage())
            ->assertJsonMissingPath('token');
    }
}
