<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Events\ArchivedConversationUpdated;
use App\Events\ConversationRead;
use App\Events\ConversationUpdated;
use App\Events\IndustryConversationRead;
use App\Events\IndustryConversationUpdated;
use App\Events\UserBlockUpdated;
use App\Models\Connection;
use App\Models\Conversation;
use App\Models\Education;
use App\Models\FcmToken;
use App\Models\Industry;
use App\Models\IndustryConversation;
use App\Models\Institution;
use App\Models\User;
use App\Models\UserProfile;
use App\Notifications\ConnectionRequestReceivedNotification;
use App\Notifications\NewIndustryMessageNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class MessagingSecurityAndReverbTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $roleName = 'user', string $firstName = 'Test', string $lastName = 'User'): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::firstOrCreate([
            'name' => $roleName,
            'guard_name' => 'api',
        ]);

        $user = User::factory()->create([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'is_verified' => true,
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

    private function connectUsers(User $a, User $b): void
    {
        Connection::create([
            'sender_id' => $a->id,
            'receiver_id' => $b->id,
            'status' => Connection::STATUS_ACCEPTED,
            'responded_at' => now(),
        ]);
    }

    private function createIndustryOwner(): array
    {
        $owner = $this->makeUser('user', 'Owner', 'Company');
        $industry = Industry::create([
            'created_by' => $owner->id,
            'name' => 'Acme Bio '.uniqid(),
            'slug' => 'acme-bio-'.uniqid(),
            'industry' => 'biotechnology',
            'status' => 'approved',
        ]);

        return [$owner, $industry];
    }

    public function test_notifications_use_broadcast_channel_when_reverb_is_configured(): void
    {
        config()->set('broadcasting.default', 'reverb');
        config()->set('broadcasting.connections.reverb.app_id', '10001');
        config()->set('broadcasting.connections.reverb.key', 'reverb-key');
        config()->set('broadcasting.connections.reverb.secret', 'reverb-secret');

        $sender = $this->makeUser();
        $receiver = $this->makeUser();
        $conn = Connection::create([
            'sender_id' => $sender->id,
            'receiver_id' => $receiver->id,
            'status' => Connection::STATUS_PENDING,
        ]);

        $notification = new ConnectionRequestReceivedNotification($conn, $sender);
        $channels = $notification->via($receiver);

        $this->assertContains('broadcast', $channels);
    }

    public function test_svg_and_html_uploads_are_blocked_in_user_and_industry_messages(): void
    {
        Storage::fake('public');
        Notification::fake();

        $user = $this->makeUser();
        $friend = $this->makeUser();
        $this->connectUsers($user, $friend);
        $conv = Conversation::betweenUsers($user->id, $friend->id);

        $svgFile = UploadedFile::fake()->createWithContent('xss.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $disguisedHtml = UploadedFile::fake()->createWithContent('fake.jpg', '<!DOCTYPE html><html><script>alert(1)</script></html>');

        $this->actingAs($user, 'api')
            ->postJson("/api/conversations/{$conv->id}/messages", [
                'type' => 'image',
                'file' => $svgFile,
            ])
            ->assertStatus(422);

        $this->actingAs($user, 'api')
            ->postJson("/api/conversations/{$conv->id}/messages", [
                'type' => 'image',
                'file' => $disguisedHtml,
            ])
            ->assertStatus(422);

        [$owner, $industry] = $this->createIndustryOwner();
        $indConv = IndustryConversation::between($industry->id, $user->id);

        $this->actingAs($owner, 'api')
            ->postJson("/api/industry-conversations/{$indConv->id}/messages", [
                'type' => 'file',
                'file' => $svgFile,
            ])
            ->assertStatus(422);
    }

    public function test_oversized_text_message_is_rejected(): void
    {
        $user = $this->makeUser();
        $friend = $this->makeUser();
        $this->connectUsers($user, $friend);
        $conv = Conversation::betweenUsers($user->id, $friend->id);

        $this->actingAs($user, 'api')
            ->postJson("/api/conversations/{$conv->id}/messages", [
                'type' => 'text',
                'message' => str_repeat('a', 5001),
            ])
            ->assertStatus(422);
    }

    public function test_non_industry_user_cannot_search_users_for_industry_messaging(): void
    {
        $regularUser = $this->makeUser();

        $this->actingAs($regularUser, 'api')
            ->getJson('/api/industry-conversations/search-users?query=Test')
            ->assertForbidden();
    }

    public function test_industry_search_escapes_sql_like_wildcards(): void
    {
        [$owner] = $this->createIndustryOwner();
        $this->makeUser('user', 'Alice', 'Wonder');

        $response = $this->actingAs($owner, 'api')
            ->getJson('/api/industry-conversations/search-users?query='.urlencode('%%'))
            ->assertOk();

        $this->assertCount(0, $response->json('data'));
    }

    public function test_industry_owner_cannot_start_conversation_with_admin_or_deleted_user(): void
    {
        [$owner] = $this->createIndustryOwner();
        $admin = $this->makeUser('admin', 'Admin', 'Account');
        $deletedUser = $this->makeUser('user', 'Deleted', 'User');
        $deletedUser->delete();

        $this->actingAs($owner, 'api')
            ->postJson("/api/industry-conversations/with-user/{$admin->id}")
            ->assertForbidden();

        $this->actingAs($owner, 'api')
            ->postJson("/api/industry-conversations/with-user/{$deletedUser->id}")
            ->assertNotFound();
    }

    public function test_industry_reaction_requires_single_emoji(): void
    {
        [$owner, $industry] = $this->createIndustryOwner();
        $user = $this->makeUser();
        $conv = IndustryConversation::between($industry->id, $user->id);

        $msg = $conv->messages()->create([
            'sender_type' => 'industry',
            'sender_id' => $owner->id,
            'type' => 'text',
            'message' => 'Hello!',
        ]);

        $this->actingAs($user, 'api')
            ->postJson("/api/industry-messages/{$msg->id}/react", ['reaction' => 'not-an-emoji'])
            ->assertStatus(422);

        $this->actingAs($user, 'api')
            ->postJson("/api/industry-messages/{$msg->id}/react", ['reaction' => '👍'])
            ->assertOk();
    }

    public function test_block_and_report_prevent_messaging_until_unblocked(): void
    {
        Event::fake([UserBlockUpdated::class]);
        Notification::fake();

        $alice = $this->makeUser('user', 'Alice', 'Smith');
        $bob = $this->makeUser('user', 'Bob', 'Jones');
        $this->connectUsers($alice, $bob);
        $conv = Conversation::betweenUsers($alice->id, $bob->id);
        $existingMessage = $conv->messages()->create([
            'sender_id' => $alice->id,
            'type' => 'text',
            'message' => 'Before block',
        ]);

        $this->actingAs($alice, 'api')
            ->postJson("/api/users/{$bob->id}/report", [
                'reason' => 'spam',
                'details' => 'Sending unsolicited messages',
                'conversation_id' => $conv->id,
                'also_block' => true,
            ])
            ->assertCreated();

        Event::assertDispatched(UserBlockUpdated::class, fn (UserBlockUpdated $e): bool => $e->recipientUserId === $alice->id && $e->otherUserId === $bob->id && $e->isBlocked === true && $e->blockedByMe === true);
        Event::assertDispatched(UserBlockUpdated::class, fn (UserBlockUpdated $e): bool => $e->recipientUserId === $bob->id && $e->otherUserId === $alice->id && $e->isBlocked === true && $e->blockedByMe === false);

        $this->assertDatabaseHas('user_reports', [
            'reporter_id' => $alice->id,
            'reported_user_id' => $bob->id,
            'reason' => 'spam',
        ]);

        $this->actingAs($bob, 'api')
            ->postJson("/api/conversations/{$conv->id}/messages", [
                'type' => 'text',
                'message' => 'Should fail',
            ])
            ->assertForbidden();

        $this->actingAs($bob, 'api')
            ->postJson("/api/messages/{$existingMessage->id}/react", [
                'reaction' => '👍',
            ])
            ->assertForbidden();

        $this->actingAs($alice, 'api')
            ->deleteJson("/api/users/{$bob->id}/block")
            ->assertOk();

        Event::assertDispatched(UserBlockUpdated::class, fn (UserBlockUpdated $e): bool => $e->recipientUserId === $bob->id && $e->otherUserId === $alice->id && $e->isBlocked === false && $e->blockedByMe === false);

        $this->actingAs($bob, 'api')
            ->postJson("/api/conversations/{$conv->id}/messages", [
                'type' => 'text',
                'message' => 'Works again',
            ])
            ->assertCreated();
    }

    public function test_read_receipts_and_industry_unread_summary_work_correctly(): void
    {
        Event::fake([ConversationRead::class, IndustryConversationRead::class, IndustryConversationUpdated::class]);
        Notification::fake();

        $alice = $this->makeUser('user', 'Alice', 'Read');
        $bob = $this->makeUser('user', 'Bob', 'Reader');
        $alice->update(['username' => 'alice-read']);
        $bob->update(['username' => 'bob-reader']);
        $this->connectUsers($alice, $bob);
        $conv = Conversation::betweenUsers($alice->id, $bob->id);

        $sent = $this->actingAs($alice, 'api')
            ->postJson("/api/conversations/{$conv->id}/messages", [
                'type' => 'text',
                'message' => 'Did you see this?',
            ])
            ->assertCreated();
        $msgId = $sent->json('data.id');

        $this->actingAs($bob, 'api')
            ->getJson("/api/conversations/{$conv->id}/messages")
            ->assertOk();

        Event::assertDispatched(ConversationRead::class, function (ConversationRead $e) use ($alice, $bob, $conv, $msgId): bool {
            $channels = array_map(fn ($channel) => $channel->name, $e->broadcastOn());

            return $e->readerId === $bob->id
                && $e->otherUserId === $alice->id
                && $e->lastReadMessageId === $msgId
                && in_array('private-conversation.'.$conv->id, $channels, true)
                && in_array('private-App.Models.User.'.$alice->id, $channels, true);
        });

        $aliceView = $this->actingAs($alice, 'api')
            ->getJson("/api/conversations/{$conv->id}/messages")
            ->assertOk();

        $aliceView->assertJsonPath('data.0.is_seen', true)
            ->assertJsonPath('other_user.username', $bob->username);

        // Industry -> User real unread summary and notification
        [$owner, $industry] = $this->createIndustryOwner();
        $indConv = IndustryConversation::between($industry->id, $alice->id);
        FcmToken::create(['user_id' => $alice->id, 'fcm_token' => 'dummy-token']);

        $this->actingAs($owner, 'api')
            ->postJson("/api/industry-conversations/{$indConv->id}/messages", [
                'type' => 'text',
                'message' => 'Interview invite',
            ])
            ->assertCreated();

        Event::assertDispatched(IndustryConversationUpdated::class, function (IndustryConversationUpdated $e) use ($alice, $industry): bool {
            $payload = $e->broadcastWith();

            return $e->receiverId === $alice->id
                && $e->totalUnreadMessages === 1
                && ($payload['scope'] ?? null) === 'user'
                && ($payload['industry']['id'] ?? null) === $industry->id
                && ($payload['industry']['name'] ?? null) === $industry->name
                && array_key_exists('logo', $payload['industry'] ?? []);
        });
        Notification::assertSentTo([$alice], NewIndustryMessageNotification::class);

        $this->actingAs($alice, 'api')
            ->postJson("/api/industry-conversations/{$indConv->id}/mark-read")
            ->assertOk();

        Event::assertDispatched(IndustryConversationRead::class, function (IndustryConversationRead $e) use ($owner, $alice, $indConv): bool {
            $channels = array_map(fn ($channel) => $channel->name, $e->broadcastOn());

            return $e->readerId === $alice->id
                && $e->otherUserId === $owner->id
                && in_array('private-industry-conversation.'.$indConv->id, $channels, true)
                && in_array('private-App.Models.User.'.$owner->id, $channels, true);
        });

        $this->actingAs($owner, 'api')
            ->getJson("/api/industry-conversations/{$indConv->id}/messages")
            ->assertOk()
            ->assertJsonPath('user.username', 'alice-read')
            ->assertJsonPath('user.has_premium', false);

        $this->actingAs($alice, 'api')
            ->getJson("/api/industry-conversations/{$indConv->id}/messages")
            ->assertOk()
            ->assertJsonPath('industry.has_premium', true);

        // Industry owner (pro_industry user without subscription row) still carries verified badge
        $this->connectUsers($alice, $owner);
        $ownerConv = Conversation::betweenUsers($alice->id, $owner->id);
        $this->actingAs($alice, 'api')
            ->getJson("/api/conversations/{$ownerConv->id}/messages")
            ->assertOk()
            ->assertJsonPath('other_user.has_premium', true);

        $this->actingAs($alice, 'api')
            ->getJson('/api/conversations')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $owner->id,
                'has_premium' => true,
            ]);
    }

    public function test_participants_can_download_message_attachment_with_content_disposition(): void
    {
        Storage::fake('public');
        Notification::fake();

        $alice = $this->makeUser('user', 'Alice', 'Smith');
        $bob = $this->makeUser('user', 'Bob', 'Jones');
        $outsider = $this->makeUser('user', 'Eve', 'Outsider');
        $this->connectUsers($alice, $bob);

        $conv = Conversation::betweenUsers($alice->id, $bob->id);
        Storage::disk('public')->put('conversations/'.$conv->id.'/sample.png', 'png-bytes');
        $message = $conv->messages()->create([
            'sender_id' => $alice->id,
            'type' => 'image',
            'file_path' => 'conversations/'.$conv->id.'/sample.png',
            'file_name' => 'close-up-portrait.png',
            'file_size' => 9,
        ]);

        $this->actingAs($outsider, 'api')
            ->get("/api/messages/{$message->id}/download")
            ->assertForbidden();

        $response = $this->actingAs($bob, 'api')
            ->get("/api/messages/{$message->id}/download")
            ->assertOk();

        $this->assertStringContainsString('attachment', (string) $response->headers->get('content-disposition'));
        $this->assertStringContainsString('close-up-portrait.png', (string) $response->headers->get('content-disposition'));
    }

    public function test_fetching_messages_with_mark_read_false_or_after_id_preserves_unread_count(): void
    {
        Notification::fake();

        $alice = $this->makeUser('user', 'Alice', 'Smith');
        $bob = $this->makeUser('user', 'Bob', 'Jones');
        $this->connectUsers($alice, $bob);

        $conv = Conversation::betweenUsers($alice->id, $bob->id);
        $first = $conv->messages()->create([
            'sender_id' => $alice->id,
            'type' => 'text',
            'message' => 'Initial message',
        ]);
        $conv->markAsReadFor($bob->id);

        $conv->messages()->create([
            'sender_id' => $alice->id,
            'type' => 'text',
            'message' => 'Unread while scrolled up',
        ]);

        Event::fake([ConversationRead::class]);

        $markFalse = $this->actingAs($bob, 'api')
            ->getJson("/api/conversations/{$conv->id}/messages?mark_read=0")
            ->assertOk();
        $markFalse->assertJsonPath('unread_count', 1);

        $afterFetch = $this->actingAs($bob, 'api')
            ->getJson("/api/conversations/{$conv->id}/messages?after_id={$first->id}")
            ->assertOk();
        $afterFetch->assertJsonPath('unread_count', 1);

        Event::assertNotDispatched(ConversationRead::class);

        $this->actingAs($bob, 'api')
            ->getJson('/api/conversations/unread-count')
            ->assertOk()
            ->assertJsonPath('data.total_unread_messages', 1);
    }

    public function test_archived_conversations_show_row_unread_count_while_excluded_from_global_header_summary(): void
    {
        Notification::fake();

        $alice = $this->makeUser('user', 'Alice', 'Smith');
        $bob = $this->makeUser('user', 'Bob', 'Jones');
        $this->connectUsers($alice, $bob);

        $conv = Conversation::betweenUsers($alice->id, $bob->id);
        $conv->archiveFor($bob->id);

        $conv->messages()->create([
            'sender_id' => $alice->id,
            'type' => 'text',
            'message' => 'Message inside archived chat',
        ]);

        // Archived list row exposes its own unread count for display inside the Archived tab
        $this->actingAs($bob, 'api')
            ->getJson('/api/conversations?status=archived')
            ->assertOk()
            ->assertJsonPath('data.0.id', $conv->id)
            ->assertJsonPath('data.0.unread_count', 1);

        // Opening archived thread with mark_read=0 also surfaces its unread count so UI can mark read when viewed
        $this->actingAs($bob, 'api')
            ->getJson("/api/conversations/{$conv->id}/messages?mark_read=0")
            ->assertOk()
            ->assertJsonPath('unread_count', 1);

        // Global header summary remains unaffected by archived conversations
        $this->actingAs($bob, 'api')
            ->getJson('/api/conversations/unread-count')
            ->assertOk()
            ->assertJsonPath('data.unread_conversation_count', 0)
            ->assertJsonPath('data.total_unread_messages', 0);
    }

    public function test_archived_chat_message_dispatches_quiet_archived_update_without_header_notification(): void
    {
        Event::fake([ArchivedConversationUpdated::class, ConversationUpdated::class]);
        Notification::fake();

        $alice = $this->makeUser('user', 'Alice', 'Smith');
        $bob = $this->makeUser('user', 'Bob', 'Jones');
        $this->connectUsers($alice, $bob);

        $conv = Conversation::betweenUsers($alice->id, $bob->id);
        $conv->archiveFor($bob->id);

        $this->actingAs($alice, 'api')
            ->postJson("/api/conversations/{$conv->id}/messages", [
                'type' => 'text',
                'message' => 'Real-time archived ping',
            ])
            ->assertCreated();

        Event::assertDispatched(
            ArchivedConversationUpdated::class,
            fn (ArchivedConversationUpdated $event): bool => $event->receiver->id === $bob->id
                && $event->conversation->id === $conv->id
                && $event->unreadCount === 1
                && $event->message?->message === 'Real-time archived ping'
        );
        Event::assertNotDispatched(ConversationUpdated::class);
    }
}
