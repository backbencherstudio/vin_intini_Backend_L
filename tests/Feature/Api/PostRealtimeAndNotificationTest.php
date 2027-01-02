<?php

use App\Events\NewsfeedPostCreated;
use App\Models\Connection;
use App\Models\Education;
use App\Models\Group;
use App\Models\Industry;
use App\Models\IndustryFollow;
use App\Models\Institution;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserBlock;
use App\Models\UserFollow;
use App\Models\UserProfile;
use App\Notifications\NewPostCreatedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
});

function createVerifiedMember(array $attributes = []): User
{
    $user = User::factory()->create(array_merge([
        'is_verified' => true,
        'profile_image' => 'profile_photos/test.jpg',
    ], $attributes));
    $user->assignRole('user');
    UserProfile::create([
        'user_id' => $user->id,
        'privacy_profile_activity' => 'everyone',
        'interests' => ['Neuroscience'],
        'about' => 'Verified researcher',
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

function subscribeCompanyPlan(User $owner): void
{
    $plan = Plan::create([
        'name' => 'Company Plan',
        'billing_rate' => 10,
        'billing_cycle' => 'monthly',
        'status' => 'active',
        'features' => ['company_profile'],
    ]);

    Subscription::create([
        'user_id' => $owner->id,
        'plan_id' => $plan->id,
        'platform' => 'stripe',
        'provider_subscription_id' => 'sub_'.$owner->id,
        'provider_customer_id' => (string) $owner->id,
        'product_id' => 'prod_company',
        'status' => 'active',
        'current_period_end' => now()->addMonth(),
    ]);
}

function connectUsers(User $author, User $recipient, bool $follow = true): void
{
    Connection::create([
        'sender_id' => $author->id,
        'receiver_id' => $recipient->id,
        'status' => Connection::STATUS_ACCEPTED,
    ]);

    if ($follow) {
        UserFollow::create([
            'follower_id' => $recipient->id,
            'following_id' => $author->id,
        ]);
    }
}

test('public post notifies connected followers only and broadcasts newsfeed event cleanly', function (): void {
    Notification::fake();
    Event::fake([NewsfeedPostCreated::class]);

    $author = createVerifiedMember();
    $connectedFollower = createVerifiedMember();
    $unfollowedConnection = createVerifiedMember();
    $blockedConnection = createVerifiedMember();
    $stranger = createVerifiedMember();

    connectUsers($author, $connectedFollower, follow: true);
    connectUsers($author, $unfollowedConnection, follow: false);
    connectUsers($author, $blockedConnection, follow: true);
    UserBlock::create([
        'blocker_id' => $blockedConnection->id,
        'blocked_id' => $author->id,
    ]);

    $res = $this->actingAs($author, 'api')
        ->postJson('/api/posts', [
            'description' => 'New clinical update for our network.',
            'visibility' => 'public',
            'who_can_comment' => 'anyone',
        ])
        ->assertOk()
        ->assertJsonPath('success', true);

    $postId = (int) $res->json('data.0.id');

    Notification::assertSentTo($connectedFollower, NewPostCreatedNotification::class, function ($notification) use ($postId, $connectedFollower): bool {
        $data = $notification->toArray($connectedFollower);

        return (int) $notification->post->id === $postId
            && $data['message'] === 'published a new post';
    });
    Notification::assertNotSentTo($unfollowedConnection, NewPostCreatedNotification::class);
    Notification::assertNotSentTo($blockedConnection, NewPostCreatedNotification::class);
    Notification::assertNotSentTo($stranger, NewPostCreatedNotification::class);
    Notification::assertNotSentTo($author, NewPostCreatedNotification::class);

    Event::assertDispatched(NewsfeedPostCreated::class, function (NewsfeedPostCreated $event) use ($postId): bool {
        $channelNames = array_map(static fn ($ch) => $ch->name, $event->broadcastOn());

        return $event->postId === $postId && in_array('private-newsfeed', $channelNames, true);
    });
});

test('connections-only post broadcasts privately to connected followers and not on shared newsfeed channel', function (): void {
    Notification::fake();
    Event::fake([NewsfeedPostCreated::class]);

    $author = createVerifiedMember();
    $connectedFollower = createVerifiedMember();
    $stranger = createVerifiedMember();

    connectUsers($author, $connectedFollower, follow: true);

    $res = $this->actingAs($author, 'api')
        ->postJson('/api/posts', [
            'description' => 'Contacts-only research milestone.',
            'visibility' => 'connections',
            'who_can_comment' => 'connections',
        ])
        ->assertOk();

    $postId = (int) $res->json('data.0.id');

    Notification::assertSentTo($connectedFollower, NewPostCreatedNotification::class);
    Notification::assertNotSentTo($stranger, NewPostCreatedNotification::class);

    Event::assertDispatched(NewsfeedPostCreated::class, function (NewsfeedPostCreated $event) use ($postId, $connectedFollower): bool {
        $channelNames = array_map(static fn ($ch) => $ch->name, $event->broadcastOn());

        return $event->postId === $postId
            && ! in_array('private-newsfeed', $channelNames, true)
            && in_array('private-App.Models.User.'.$connectedFollower->id, $channelNames, true);
    });
});

test('respects privacy_profile_activity only_connected and nobody settings', function (): void {
    Notification::fake();
    Event::fake([NewsfeedPostCreated::class]);

    $author = createVerifiedMember();
    $connectedFollower = createVerifiedMember();
    connectUsers($author, $connectedFollower, follow: true);

    $author->profile->update(['privacy_profile_activity' => 'only_connected']);

    $this->actingAs($author, 'api')
        ->postJson('/api/posts', [
            'description' => 'Restricted activity public post.',
            'visibility' => 'public',
            'who_can_comment' => 'anyone',
        ])
        ->assertOk();

    Event::assertDispatched(NewsfeedPostCreated::class, function (NewsfeedPostCreated $event) use ($connectedFollower): bool {
        $channelNames = array_map(static fn ($ch) => $ch->name, $event->broadcastOn());

        return ! in_array('private-newsfeed', $channelNames, true)
            && in_array('private-App.Models.User.'.$connectedFollower->id, $channelNames, true);
    });

    Notification::fake();
    Event::fake([NewsfeedPostCreated::class]);

    $author->profile->update(['privacy_profile_activity' => 'nobody']);

    $this->actingAs($author, 'api')
        ->postJson('/api/posts', [
            'description' => 'Hidden activity post.',
            'visibility' => 'public',
            'who_can_comment' => 'anyone',
        ])
        ->assertOk();

    Notification::assertNothingSent();
    Event::assertNotDispatched(NewsfeedPostCreated::class);
});

test('group post notifies and broadcasts only to active non-banned group members', function (): void {
    Notification::fake();
    Event::fake([NewsfeedPostCreated::class]);

    $author = createVerifiedMember();
    $activeMember = createVerifiedMember();
    $bannedMember = createVerifiedMember();
    $mutedMember = createVerifiedMember();

    $group = Group::create([
        'name' => 'Cognitive Behavioral Researchers',
        'description' => 'Clinical discussions',
        'type' => 'private',
        'creator_id' => $author->id,
    ]);

    $group->users()->attach($author->id, ['role' => 'admin', 'status' => 'approved']);
    $group->users()->attach($activeMember->id, ['role' => 'member', 'status' => 'approved']);
    $group->users()->attach($bannedMember->id, ['role' => 'member', 'status' => 'banned']);
    $group->users()->attach($mutedMember->id, ['role' => 'member', 'status' => 'approved', 'notification_status' => false]);

    $res = $this->actingAs($author, 'api')
        ->postJson('/api/posts', [
            'description' => 'Group protocol update.',
            'visibility' => 'groups',
            'group_ids' => [$group->id],
            'who_can_comment' => 'anyone',
        ])
        ->assertOk();

    $postId = (int) $res->json('data.0.id');

    Notification::assertSentTo($activeMember, NewPostCreatedNotification::class, function ($notification) use ($activeMember, $group): bool {
        $data = $notification->toArray($activeMember);

        return $data['message'] === 'posted in '.$group->name;
    });
    Notification::assertNotSentTo($bannedMember, NewPostCreatedNotification::class);
    Notification::assertNotSentTo($author, NewPostCreatedNotification::class);
    // Turned this group's notifications off: no notification, but the post still reaches their feed.
    Notification::assertNotSentTo($mutedMember, NewPostCreatedNotification::class);

    Event::assertDispatched(NewsfeedPostCreated::class, function (NewsfeedPostCreated $event) use ($postId, $activeMember, $bannedMember, $mutedMember): bool {
        $channelNames = array_map(static fn ($ch) => $ch->name, $event->broadcastOn());

        return $event->postId === $postId
            && $event->visibility === 'groups'
            && in_array('private-App.Models.User.'.$activeMember->id, $channelNames, true)
            && in_array('private-App.Models.User.'.$mutedMember->id, $channelNames, true)
            && ! in_array('private-App.Models.User.'.$bannedMember->id, $channelNames, true)
            && ! in_array('private-newsfeed', $channelNames, true);
    });
});

test('industry post notifies followers and respects public vs followers visibility on realtime feed', function (): void {
    Notification::fake();
    Event::fake([NewsfeedPostCreated::class]);

    $owner = createVerifiedMember();
    subscribeCompanyPlan($owner);
    $follower = createVerifiedMember();
    $nonFollower = createVerifiedMember();

    $industry = Industry::create([
        'name' => 'MindPulse Biotech',
        'slug' => 'mindpulse-biotech',
        'industry' => 'biotechnology',
        'tagline' => 'Diagnostics',
        'created_by' => $owner->id,
        'authorization_confirmed' => true,
        'authorization_confirmed_at' => now(),
    ]);

    IndustryFollow::create([
        'user_id' => $follower->id,
        'industry_id' => $industry->id,
    ]);

    $this->actingAs($owner, 'api')
        ->postJson('/api/industry/post/create', [
            'content' => 'Followers-only announcement.',
            'visibility' => 'followers',
            'who_can_comment' => 'anyone',
        ])
        ->assertStatus(201);

    Notification::assertSentTo($follower, NewPostCreatedNotification::class);
    Notification::assertNotSentTo($nonFollower, NewPostCreatedNotification::class);
    Event::assertDispatched(NewsfeedPostCreated::class, function (NewsfeedPostCreated $event) use ($follower): bool {
        $channelNames = array_map(static fn ($ch) => $ch->name, $event->broadcastOn());

        return $event->visibility === 'followers'
            && in_array('private-App.Models.User.'.$follower->id, $channelNames, true)
            && ! in_array('private-newsfeed', $channelNames, true);
    });
});
