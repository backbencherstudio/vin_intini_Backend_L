<?php

namespace Tests\Feature\Api;

use App\Models\ContactUs;
use App\Models\LoginActivity;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
    }

    public function test_admin_web_login_gives_the_same_message_for_member_credentials_and_wrong_passwords(): void
    {
        $member = User::factory()->create([
            'email' => 'member@example.com',
            'password' => Hash::make('Secret123'),
            'is_verified' => true,
        ]);
        $member->assignRole('user');

        $this->post('/admin/login-submit', [
            'email' => 'member@example.com',
            'password' => 'Secret123',
        ])->assertRedirect()->assertSessionHasErrors(['email' => 'Invalid credentials.']);

        $this->post('/admin/login-submit', [
            'email' => 'member@example.com',
            'password' => 'WrongPassword1',
        ])->assertRedirect()->assertSessionHasErrors(['email' => 'Invalid credentials.']);

        $this->assertGuest('web');
    }

    public function test_admin_web_login_is_throttled(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->post('/admin/login-submit', [
                'email' => 'nobody@example.com',
                'password' => 'WrongPassword1',
            ])->assertRedirect();
        }

        $this->post('/admin/login-submit', [
            'email' => 'nobody@example.com',
            'password' => 'WrongPassword1',
        ])->assertStatus(429);
    }

    public function test_breeze_web_registration_route_is_not_registered(): void
    {
        $this->post('/register', [
            'name' => 'Junk',
            'email' => 'junk@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertNotFound();

        $this->assertDatabaseMissing('users', ['email' => 'junk@example.com']);
    }

    public function test_login_alert_trust_link_only_shows_a_confirmation_page(): void
    {
        $activity = $this->makeUnresolvedActivity();

        $trustUrl = URL::temporarySignedRoute('security.email-resolve', now()->addHour(), [
            'id' => $activity->id,
            'action' => 'trust',
        ]);

        $response = $this->get($trustUrl)
            ->assertOk()
            ->assertSee('Yes, trust this device');

        $activity->refresh();
        $this->assertFalse((bool) $activity->is_resolved);
        $this->assertFalse((bool) $activity->is_trusted);

        // The button posts to a signed URL that performs the trust.
        $this->post($response->viewData('confirmUrl'))->assertOk()->assertSee('Device Trusted');

        $activity->refresh();
        $this->assertTrue((bool) $activity->is_resolved);
        $this->assertTrue((bool) $activity->is_trusted);
    }

    public function test_login_alert_trust_confirmation_requires_a_valid_signature(): void
    {
        $activity = $this->makeUnresolvedActivity();

        $this->post("/security/email-resolve/{$activity->id}/trust")->assertForbidden();

        $this->assertFalse((bool) $activity->fresh()->is_trusted);
    }

    public function test_contact_submit_ignores_admin_only_fields(): void
    {
        Notification::fake();

        $this->postJson('/api/contact-submit', [
            'name' => 'Jane',
            'email' => 'jane@example.com',
            'message' => 'Hello there',
            'status' => 'replied',
            'admin_note' => 'injected',
            'replied_at' => now()->toDateTimeString(),
        ])->assertCreated();

        $contact = ContactUs::where('email', 'jane@example.com')->firstOrFail();
        $this->assertSame('unread', $contact->fresh()->status);
        $this->assertNull($contact->admin_note);
        $this->assertNull($contact->replied_at);
    }

    public function test_contact_submit_is_throttled(): void
    {
        Notification::fake();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/contact-submit', [
                'name' => 'Jane',
                'email' => 'jane@example.com',
                'message' => "Message {$i}",
            ])->assertCreated();
        }

        $this->postJson('/api/contact-submit', [
            'name' => 'Jane',
            'email' => 'jane@example.com',
            'message' => 'One too many',
        ])->assertStatus(429);
    }

    public function test_cors_does_not_allow_arbitrary_subdomains(): void
    {
        $this->assertSame([], config('cors.allowed_origins_patterns'));

        $this->withHeaders([
            'Origin' => 'https://evil.softvenceomegaforce.cloud',
            'Access-Control-Request-Method' => 'POST',
        ])->options('/api/login')
            ->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    private function makeUnresolvedActivity(): LoginActivity
    {
        $user = User::factory()->create(['is_verified' => true]);
        $user->assignRole('user');

        return LoginActivity::create([
            'user_id' => $user->id,
            'token_id' => 'alert-jti',
            'device' => 'Desktop (Windows)',
            'browser' => 'Chrome',
            'ip_address' => '203.0.113.5',
            'status' => 'Successful',
            'is_active' => true,
            'is_trusted' => false,
            'is_resolved' => false,
            'login_at' => now(),
        ]);
    }
}
