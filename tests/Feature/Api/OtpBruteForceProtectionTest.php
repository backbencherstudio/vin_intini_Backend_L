<?php

namespace Tests\Feature\Api;

use App\Enums\OtpType;
use App\Http\Middleware\ThrottleRequestsPerRoute;
use App\Models\Otp;
use App\Models\User;
use App\Services\Auth\OtpAttemptGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class OtpBruteForceProtectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
    }

    private function storeOtp(User $user, OtpType $type, string $otp = '4321'): void
    {
        Otp::updateOrCreate(
            ['user_id' => $user->id, 'type' => $type->value],
            ['otp' => $otp, 'expires_at' => now()->addMinutes(3), 'verified_at' => null],
        );
    }

    public function test_password_reset_does_not_accept_a_direct_otp(): void
    {
        $user = User::factory()->create([
            'email' => 'direct-otp@example.com',
            'password' => Hash::make('OldPassword1'),
        ]);
        $this->storeOtp($user, OtpType::PASSWORD_RESET);

        $this->postJson('/api/password-reset', [
            'email' => $user->email,
            'otp' => '4321',
            'new_password' => 'NewPassword1',
            'new_password_confirmation' => 'NewPassword1',
        ])->assertStatus(422)->assertJsonPath('status', false);

        $this->assertTrue(Hash::check('OldPassword1', $user->fresh()->password));
    }

    public function test_forgot_password_verify_locks_the_email_after_the_failure_budget_across_new_codes(): void
    {
        $this->withoutMiddleware(ThrottleRequestsPerRoute::class);
        $user = User::factory()->create(['email' => 'reset-budget@example.com']);

        for ($i = 0; $i < OtpAttemptGuard::MAX_FAILURES_PER_HOUR; $i++) {
            // Requesting a fresh code must not reset the per-email budget.
            $this->storeOtp($user, OtpType::PASSWORD_RESET);

            $response = $this->postJson('/api/verify-otp', [
                'email' => $user->email,
                'otp' => '0000',
            ]);
            $this->assertContains($response->status(), [400, 429]);
        }

        $this->storeOtp($user, OtpType::PASSWORD_RESET);

        $this->postJson('/api/verify-otp', [
            'email' => $user->email,
            'otp' => '4321',
        ])->assertStatus(429)
            ->assertJsonPath('message', app(OtpAttemptGuard::class)->lockedMessage())
            ->assertJsonMissingPath('reset_token');
    }

    public function test_register_verify_otp_locks_the_email_after_the_failure_budget_across_new_codes(): void
    {
        $this->withoutMiddleware(ThrottleRequestsPerRoute::class);
        $user = User::factory()->create([
            'email' => 'register-budget@example.com',
            'is_verified' => false,
        ]);
        $user->assignRole('user');

        for ($i = 0; $i < OtpAttemptGuard::MAX_FAILURES_PER_HOUR; $i++) {
            $this->storeOtp($user, OtpType::REGISTRATION);

            $response = $this->postJson('/api/register/verify-otp', [
                'email' => $user->email,
                'otp' => '0000',
            ]);
            $this->assertContains($response->status(), [400, 429]);
        }

        $this->storeOtp($user, OtpType::REGISTRATION);

        $this->postJson('/api/register/verify-otp', [
            'email' => $user->email,
            'otp' => '4321',
        ])->assertStatus(429)
            ->assertJsonPath('message', app(OtpAttemptGuard::class)->lockedMessage())
            ->assertJsonMissingPath('token');

        $this->assertFalse((bool) $user->fresh()->is_verified);
    }

    public function test_attempt_counter_counts_the_first_failure(): void
    {
        $guard = app(OtpAttemptGuard::class);

        $this->assertSame(1, $guard->incrementCounter('otp_attempts:test:first', 300));
        $this->assertSame(2, $guard->incrementCounter('otp_attempts:test:first', 300));
    }

    public function test_successful_verification_clears_the_failure_budget(): void
    {
        $this->withoutMiddleware(ThrottleRequestsPerRoute::class);
        $guard = app(OtpAttemptGuard::class);
        $user = User::factory()->create(['email' => 'reset-clear@example.com']);

        for ($i = 0; $i < OtpAttemptGuard::MAX_FAILURES_PER_HOUR - 1; $i++) {
            $guard->recordFailure('password_reset', $user->email);
        }

        $this->storeOtp($user, OtpType::PASSWORD_RESET);
        $this->postJson('/api/verify-otp', ['email' => $user->email, 'otp' => '4321'])
            ->assertOk()
            ->assertJsonStructure(['reset_token']);

        for ($i = 0; $i < OtpAttemptGuard::MAX_FAILURES_PER_HOUR - 1; $i++) {
            $guard->recordFailure('password_reset', $user->email);
        }

        $this->assertFalse($guard->isLocked('password_reset', $user->email));
    }
}
