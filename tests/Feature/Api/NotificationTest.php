<?php

namespace Tests\Feature\Api;

use App\Models\Connection;
use App\Models\Education;
use App\Models\FcmToken;
use App\Models\Institution;
use App\Models\Post;
use App\Models\User;
use App\Models\UserProfile;
use App\Notifications\ConnectionRequestAcceptedNotification;
use App\Notifications\ConnectionRequestReceivedNotification;
use App\Notifications\PostLikedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use NotificationChannels\Fcm\FcmChannel;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class NotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_get_their_notifications(): void
    {
        config()->set('broadcasting.default', 'pusher');
        config()->set('broadcasting.connections.pusher.app_id', 'test-app-id');
        config()->set('broadcasting.connections.pusher.key', 'test-key');
        config()->set('broadcasting.connections.pusher.secret', 'test-secret');

        $sender = $this->makeUser();
        $receiver = $this->makeUser();

        // Create a connection request which triggers notification
        $this->actingAs($sender, 'api')->postJson('/api/connections/request', [
            'user_id' => $receiver->id,
        ]);

        // Get notifications
        $response = $this->actingAs($receiver, 'api')->getJson('/api/notifications');

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('total_page', 1)
            ->assertJsonPath('stats.total_notifications', 1)
            ->assertJsonPath('stats.unread_notifications', 1)
            ->assertJsonCount(1, 'data');

        $notification = $response->json('data')[0];
        // The API reports the short class name (ec1fbda).
        $this->assertSame(class_basename(ConnectionRequestReceivedNotification::class), $notification['type']);
        $this->assertFalse($notification['is_read']);
    }

    public function test_user_can_get_unread_count(): void
    {
        config()->set('broadcasting.default', 'pusher');
        config()->set('broadcasting.connections.pusher.app_id', 'test-app-id');
        config()->set('broadcasting.connections.pusher.key', 'test-key');
        config()->set('broadcasting.connections.pusher.secret', 'test-secret');

        $sender = $this->makeUser();
        $receiver = $this->makeUser();

        $this->actingAs($sender, 'api')->postJson('/api/connections/request', [
            'user_id' => $receiver->id,
        ]);

        $response = $this->actingAs($receiver, 'api')->getJson('/api/notifications/unread-count');

        $response
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.unread_count', 1);
    }

    public function test_user_can_get_realtime_config(): void
    {
        $this->markTestSkipped('endpoint removed in 26fc0b3');

        config()->set('broadcasting.default', 'pusher');
        config()->set('broadcasting.connections.pusher.app_id', 'test-app-id');
        config()->set('broadcasting.connections.pusher.key', 'test-key');
        config()->set('broadcasting.connections.pusher.secret', 'test-secret');
        config()->set('broadcasting.connections.pusher.options.cluster', 'mt1');
        config()->set('broadcasting.connections.pusher.options.host', 'api-mt1.pusher.com');
        config()->set('broadcasting.connections.pusher.options.port', 443);
        config()->set('broadcasting.connections.pusher.options.scheme', 'https');

        $user = $this->makeUser();

        $response = $this->actingAs($user, 'api')->getJson('/api/notifications/realtime-config');

        $response
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.broadcaster', 'pusher')
            ->assertJsonPath('data.pusher.key', 'test-key')
            ->assertJsonPath('data.pusher.cluster', 'mt1')
            ->assertJsonPath('data.auth_endpoint', url('/api/broadcasting/auth'))
            ->assertJsonPath('data.user_channel', 'App.Models.User.{id}')
            ->assertJsonPath('data.notifications.received', ConnectionRequestReceivedNotification::class)
            ->assertJsonPath('data.notifications.accepted', ConnectionRequestAcceptedNotification::class)
            ->assertJsonPath('data.api.list', url('/api/notifications'))
            ->assertJsonPath('data.api.unread_count', url('/api/notifications/unread-count'));
    }

    public function test_user_can_mark_notification_as_read(): void
    {
        config()->set('broadcasting.default', 'pusher');
        config()->set('broadcasting.connections.pusher.app_id', 'test-app-id');
        config()->set('broadcasting.connections.pusher.key', 'test-key');
        config()->set('broadcasting.connections.pusher.secret', 'test-secret');

        $sender = $this->makeUser();
        $receiver = $this->makeUser();

        $this->actingAs($sender, 'api')->postJson('/api/connections/request', [
            'user_id' => $receiver->id,
        ]);

        $notification = $receiver->notifications()->first();

        $response = $this->actingAs($receiver, 'api')->postJson("/api/notifications/{$notification->id}/mark-as-read");

        $response
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.is_read', true);

        $this->assertNotNull($receiver->notifications()->first()->read_at);
    }

    public function test_user_can_mark_all_notifications_as_read(): void
    {
        config()->set('broadcasting.default', 'pusher');
        config()->set('broadcasting.connections.pusher.app_id', 'test-app-id');
        config()->set('broadcasting.connections.pusher.key', 'test-key');
        config()->set('broadcasting.connections.pusher.secret', 'test-secret');

        $this->makeUser();
        $receiver = $this->makeUser();

        // Create multiple notifications
        for ($i = 0; $i < 3; $i++) {
            $newSender = $this->makeUser();
            $this->actingAs($newSender, 'api')->postJson('/api/connections/request', [
                'user_id' => $receiver->id,
            ]);
        }

        $response = $this->actingAs($receiver, 'api')->postJson('/api/notifications/mark-all-as-read');

        $response
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.updated_count', 3);
    }

    public function test_user_can_delete_notification(): void
    {
        config()->set('broadcasting.default', 'pusher');
        config()->set('broadcasting.connections.pusher.app_id', 'test-app-id');
        config()->set('broadcasting.connections.pusher.key', 'test-key');
        config()->set('broadcasting.connections.pusher.secret', 'test-secret');

        $sender = $this->makeUser();
        $receiver = $this->makeUser();

        $this->actingAs($sender, 'api')->postJson('/api/connections/request', [
            'user_id' => $receiver->id,
        ]);

        $notification = $receiver->notifications()->first();

        $response = $this->actingAs($receiver, 'api')->deleteJson("/api/notifications/{$notification->id}");

        $response
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $this->assertCount(0, $receiver->notifications);
    }

    public function test_user_can_delete_all_notifications(): void
    {
        config()->set('broadcasting.default', 'pusher');
        config()->set('broadcasting.connections.pusher.app_id', 'test-app-id');
        config()->set('broadcasting.connections.pusher.key', 'test-key');
        config()->set('broadcasting.connections.pusher.secret', 'test-secret');

        $this->makeUser();
        $receiver = $this->makeUser();

        for ($i = 0; $i < 3; $i++) {
            $newSender = $this->makeUser();
            $this->actingAs($newSender, 'api')->postJson('/api/connections/request', [
                'user_id' => $receiver->id,
            ]);
        }

        $response = $this->actingAs($receiver, 'api')->deleteJson('/api/notifications');

        $response
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.deleted_count', 3);
    }

    public function test_user_can_filter_unread_notifications(): void
    {
        config()->set('broadcasting.default', 'pusher');
        config()->set('broadcasting.connections.pusher.app_id', 'test-app-id');
        config()->set('broadcasting.connections.pusher.key', 'test-key');
        config()->set('broadcasting.connections.pusher.secret', 'test-secret');

        $this->makeUser();
        $receiver = $this->makeUser();

        for ($i = 0; $i < 3; $i++) {
            $newSender = $this->makeUser();
            $this->actingAs($newSender, 'api')->postJson('/api/connections/request', [
                'user_id' => $receiver->id,
            ]);
        }

        // Mark one as read
        $notifications = $receiver->notifications()->get();
        $notifications->first()->update(['read_at' => now()]);

        $response = $this->actingAs($receiver, 'api')->getJson('/api/notifications?unread_only=true');

        $response
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('total', 2)
            ->assertJsonPath('total_page', 1)
            ->assertJsonPath('filters.unread_only', true)
            // Stats count every notification, not just the unread ones (5d129ce).
            ->assertJsonPath('stats.total_notifications', 3)
            ->assertJsonPath('stats.unread_notifications', 2)
            ->assertJsonCount(2, 'data');
    }

    public function test_connection_and_social_notifications_safely_skip_unconfigured_fcm_and_broadcast(): void
    {
        $sender = $this->makeUser();
        $receiver = $this->makeUser();

        FcmToken::create([
            'user_id' => $receiver->id,
            'fcm_token' => 'device-token-without-firebase-file',
        ]);

        $connection = Connection::create([
            'sender_id' => $sender->id,
            'receiver_id' => $receiver->id,
            'status' => Connection::STATUS_PENDING,
        ]);

        config()->set('firebase.projects.app.credentials', 'storage/app/firebase/missing-credentials.json');
        config()->set('broadcasting.default', 'null');

        $connectionNotification = new ConnectionRequestReceivedNotification($connection, $sender);
        $channels = $connectionNotification->via($receiver);

        $this->assertSame(['database'], $channels);
        $this->assertNotContains(FcmChannel::class, $channels);
        $this->assertTrue($connectionNotification->deleteWhenMissingModels);

        $post = new Post(['user_id' => $receiver->id, 'description' => 'Sample']);
        $post->id = 999;
        $postLiked = new PostLikedNotification($sender, $post);

        $this->assertSame(['database'], $postLiked->via($receiver));
        $this->assertTrue($postLiked->deleteWhenMissingModels);
    }

    private function makeUser(?string $firstName = null, ?string $lastName = null): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::firstOrCreate([
            'name' => 'user',
            'guard_name' => 'api',
        ]);

        $user = User::factory()->create([
            'is_verified' => true,
            'first_name' => $firstName ?? fake()->firstName(),
            'last_name' => $lastName ?? fake()->lastName(),
            'title' => fake()->jobTitle(),
            'profile_image' => 'profile_photos/test.jpg',
        ]);

        $user->assignRole($role);
        UserProfile::create([
            'user_id' => $user->id,
            'interests' => ['Neuroscience'],
            'about' => 'Test bio',
            'setup_education_completed' => true,
            'setup_alerts_completed' => true,
        ]);
        $institution = Institution::firstOrCreate(
            ['name' => 'Test University'],
            ['type' => 'University', 'country' => 'Bangladesh', 'is_verified' => true],
        );
        Education::create([
            'user_id' => $user->id,
            'institution_id' => $institution->id,
            'degree' => "Bachelor's Degree",
            'field_study' => 'Neuroscience',
            'start_month' => 'January',
            'start_year' => '2020',
            'is_current' => true,
        ]);

        return $user;
    }
}
