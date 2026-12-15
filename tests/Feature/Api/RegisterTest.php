<?php

namespace Tests\Feature\Api;

use App\Enums\OtpType;
use App\Models\Otp;
use App\Models\User;
use App\Notifications\RegisterOtpNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class RegisterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
    }

    public function test_new_user_registers_with_email_and_password(): void
    {
        Notification::fake();

        $response = $this->postJson('/api/register', [
            'email' => 'john@example.com',
            'password' => 'secret123',
            'terms' => true,
            'first_name' => 'John',
            'last_name' => 'Doe',
            'title' => 'Software Engineer',
            'mobile' => '01712345678',
        ]);

        $response
            ->assertStatus(201)
            ->assertJsonPath('status', true);

        $this->assertDatabaseHas('users', [
            'email' => 'john@example.com',
            'is_verified' => false,
        ]);

        $user = User::where('email', 'john@example.com')->first();
        Notification::assertSentTo($user, RegisterOtpNotification::class);
        $this->assertTrue($user->hasRole('user'));

        $otpRecord = Otp::where('user_id', $user->id)
            ->where('type', OtpType::REGISTRATION->value)
            ->first();
        $this->assertNotNull($otpRecord);
        $this->assertTrue($otpRecord->expires_at->greaterThan(now()));

        $this->assertNull($user->first_name);
        $this->assertNull($user->mobile);
    }

    public function test_registration_resends_otp_for_existing_unverified_user(): void
    {
        Notification::fake();

        $user = User::create([
            'email' => 'john@example.com',
            'password' => bcrypt('oldpass123'),
            'first_name' => 'Old',
            'is_verified' => false,
        ]);

        $response = $this->postJson('/api/register', [
            'email' => 'john@example.com',
            'password' => 'newpass123',
            'terms' => true,
            'first_name' => 'John',
            'last_name' => 'Doe',
        ]);

        $response
            ->assertOk()
            ->assertJsonPath('status', true);

        $user->refresh();

        $this->assertNotEquals('oldpass123', $user->password);
        $this->assertFalse($user->is_verified);

        $otpRecord = Otp::where('user_id', $user->id)
            ->where('type', OtpType::REGISTRATION->value)
            ->first();
        $this->assertNotNull($otpRecord);
        $this->assertTrue($otpRecord->expires_at->greaterThan(now()));
    }

    public function test_register_with_an_email_pending_deletion_returns_conflict(): void
    {
        Notification::fake();

        $user = User::factory()->create([
            'email' => 'leaving@example.com',
            'is_verified' => true,
        ]);
        $user->delete();

        $this->postJson('/api/register', [
            'email' => 'leaving@example.com',
            'password' => 'secret123',
            'terms' => true,
        ])->assertStatus(409)
            ->assertJsonPath('status', 'pending_deletion');

        $this->assertSoftDeleted('users', ['id' => $user->id]);
        $this->assertSame(1, User::withTrashed()->where('email', 'leaving@example.com')->count());
        Notification::assertNothingSent();
    }
}
