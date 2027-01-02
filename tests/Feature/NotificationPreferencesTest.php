<?php

namespace Tests\Feature;

use App\Models\Industry;
use App\Models\User;
use App\Models\UserNotificationPreference;
use App\Models\UserProfile;
use App\Notifications\ConnectionRequestEmailNotification;
use App\Notifications\PostLikedNotification;
use App\Notifications\ReportOutcomeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Events\NotificationSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use NotificationChannels\Fcm\FcmChannel;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class NotificationPreferencesTest extends TestCase
{
    use RefreshDatabase;

    private function member(): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create(['is_verified' => true]);
        $user->assignRole(Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']));
        UserProfile::create(['user_id' => $user->id]);

        return $user;
    }

    private function companyOwner(): User
    {
        $user = $this->member();
        Industry::create([
            'created_by' => $user->id,
            'name' => 'Tech Corp',
            'slug' => 'tech-corp-'.uniqid(),
            'status' => 'approved',
        ]);

        return $user;
    }

    private function likeFrom(User $sender): PostLikedNotification
    {
        return new PostLikedNotification($sender, (object) ['id' => 7]);
    }

    public function test_every_notification_class_belongs_to_exactly_one_category(): void
    {
        $listed = collect(config('notifications.categories'))->flatMap(fn (array $category): array => $category['notifications']);

        $classes = collect(File::files(app_path('Notifications')))
            ->map(fn ($file): string => 'App\\Notifications\\'.$file->getFilenameWithoutExtension());

        $this->assertSame([], $classes->diff($listed)->values()->all(), 'Add these notifications to config/notifications.php');
        $this->assertSame($listed->count(), $listed->unique()->count(), 'A notification is listed in two categories');
    }

    public function test_a_member_sees_their_categories_with_the_defaults(): void
    {
        $response = $this->actingAs($this->member(), 'api')->getJson('/api/user/notification-preferences');

        $response->assertOk()->assertJsonPath('success', true);

        $categories = collect($response->json('data.categories'))->keyBy('key');

        $this->assertSame(['in_app' => true, 'push' => null, 'email' => null], $categories['post_activity']['channels']);
        $this->assertTrue($categories['account_security']['locked']);
        $this->assertArrayNotHasKey('job_posts', $categories, 'Company categories are for company owners only');
        $this->assertArrayNotHasKey('staff', $categories);
        $this->assertCount(3, $response->json('data.channels'));
    }

    public function test_a_company_owner_also_sees_the_company_categories(): void
    {
        $response = $this->actingAs($this->companyOwner(), 'api')->getJson('/api/user/notification-preferences');

        $keys = collect($response->json('data.categories'))->pluck('key');

        $this->assertContains('job_posts', $keys);
        $this->assertContains('products_ads', $keys);
    }

    public function test_a_member_turns_a_category_off_and_back_on(): void
    {
        $member = $this->member();

        $this->actingAs($member, 'api')
            ->putJson('/api/user/notification-preferences', [
                'preferences' => [['category' => 'connections', 'channel' => 'email', 'enabled' => false]],
            ])
            ->assertOk()
            ->assertJsonPath('message', 'Notification settings saved.');

        $this->assertDatabaseHas('user_notification_preferences', [
            'user_id' => $member->id, 'category' => 'connections', 'channel' => 'email', 'enabled' => false,
        ]);

        $this->actingAs($member, 'api')
            ->putJson('/api/user/notification-preferences', [
                'preferences' => [['category' => 'connections', 'channel' => 'email', 'enabled' => true]],
            ])
            ->assertOk();

        $this->assertDatabaseMissing('user_notification_preferences', ['user_id' => $member->id]);
    }

    public function test_locked_categories_and_unused_channels_cannot_be_changed(): void
    {
        $member = $this->member();

        $this->actingAs($member, 'api')
            ->putJson('/api/user/notification-preferences', [
                'preferences' => [
                    ['category' => 'account_security', 'channel' => 'email', 'enabled' => false],
                    ['category' => 'post_activity', 'channel' => 'email', 'enabled' => false],
                    ['category' => 'unknown', 'channel' => 'push', 'enabled' => false],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['preferences.0', 'preferences.1', 'preferences.2']);

        $this->assertDatabaseCount('user_notification_preferences', 0);
    }

    public function test_a_category_turned_off_is_not_delivered_and_others_still_are(): void
    {
        $sender = $this->member();
        $mutedMember = $this->member();
        $otherMember = $this->member();

        UserNotificationPreference::factory()->create([
            'user_id' => $mutedMember->id, 'category' => 'post_activity', 'channel' => 'in_app', 'enabled' => false,
        ]);

        $mutedMember->notifyNow($this->likeFrom($sender));
        $otherMember->notifyNow($this->likeFrom($sender));

        $this->assertSame(0, $mutedMember->notifications()->count());
        $this->assertSame(1, $otherMember->notifications()->count());
    }

    public function test_notifications_already_delivered_stay_after_a_category_is_turned_off(): void
    {
        $sender = $this->member();
        $member = $this->member();

        $member->notifyNow($this->likeFrom($sender));

        $this->actingAs($member, 'api')
            ->putJson('/api/user/notification-preferences', [
                'preferences' => [['category' => 'post_activity', 'channel' => 'in_app', 'enabled' => false]],
            ])
            ->assertOk();

        $member->notifyNow($this->likeFrom($sender));

        $this->assertSame(1, $member->notifications()->count());
    }

    public function test_the_setting_applies_per_channel(): void
    {
        $member = $this->member();
        $request = new ConnectionRequestEmailNotification($this->member(), $member, null);

        UserNotificationPreference::factory()->create([
            'user_id' => $member->id, 'category' => 'connections', 'channel' => 'email', 'enabled' => false,
        ]);

        $this->assertFalse(Event::until(new NotificationSending($member, $request, 'mail')));
        $this->assertNull(Event::until(new NotificationSending($member, $request, FcmChannel::class)));
    }

    public function test_locked_notices_are_always_delivered(): void
    {
        $member = $this->member();

        UserNotificationPreference::factory()->create([
            'user_id' => $member->id, 'category' => 'trust_safety', 'channel' => 'in_app', 'enabled' => false,
        ]);

        $notice = new ReportOutcomeNotification(1, 'post', ReportOutcomeNotification::OUTCOME_ACTION_TAKEN);

        $this->assertNull(Event::until(new NotificationSending($member, $notice, 'database')));
    }
}
