<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Comment;
use App\Models\Connection;
use App\Models\Education;
use App\Models\Group;
use App\Models\Institution;
use App\Models\Post;
use App\Models\Reply;
use App\Models\User;
use App\Models\UserFollow;
use App\Models\UserProfile;
use App\Notifications\CommentRepliedNotification;
use App\Notifications\ConnectionRequestEmailNotification;
use App\Notifications\PostLikedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Regression tests for the pre-launch social audit: who may remove, comment, like,
 * invite, post into a group and see a single post.
 */
class SocialAuditFixesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
    }

    private function person(array $profile = []): User
    {
        $user = User::factory()->create(['is_verified' => true, 'profile_image' => 'profile_photos/test.jpg']);
        $user->assignRole('user');

        UserProfile::create(array_merge([
            'user_id' => $user->id,
            'interests' => ['Neuroscience'],
            'about' => 'Bio',
            'setup_education_completed' => true,
            'setup_alerts_completed' => true,
        ], $profile));

        $institution = Institution::firstOrCreate(
            ['name' => 'Test University'],
            ['type' => 'University', 'country' => 'United States', 'is_verified' => true],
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

    private function connect(User $a, User $b): Connection
    {
        $connection = Connection::create(['sender_id' => $a->id, 'receiver_id' => $b->id, 'status' => Connection::STATUS_ACCEPTED]);
        UserFollow::create(['follower_id' => $a->id, 'following_id' => $b->id]);
        UserFollow::create(['follower_id' => $b->id, 'following_id' => $a->id]);

        return $connection;
    }

    private function group(User $creator, string $type = 'public', bool $memberInvites = true): Group
    {
        $group = Group::create([
            'name' => 'Brain Talk',
            'description' => 'Neuroscience chat',
            'industry' => ['Neuroscience'],
            'creator_id' => $creator->id,
            'type' => $type,
            'discoverability' => 'listed',
            'allow_member_invites' => $memberInvites,
        ]);
        $group->members()->attach($creator->id, ['role' => 'admin', 'status' => 'active']);

        return $group;
    }

    public function test_removing_a_member_never_deletes_another_connection_with_the_same_row_id(): void
    {
        $me = $this->person();
        $other = $this->person();
        $target = $this->person();

        $this->connect($me, $target);
        // Make a connection with $other whose row id equals $target's user id.
        DB::table('connections')->where('sender_id', $me->id)->where('receiver_id', $target->id)->update(['id' => $target->id + 500]);
        $collision = $this->connect($me, $other);
        DB::table('connections')->where('id', $collision->id)->update(['id' => $target->id]);

        $this->actingAs($me, 'api')->deleteJson("/api/connections/{$target->id}/remove")->assertOk();

        $this->assertDatabaseMissing('connections', ['sender_id' => $me->id, 'receiver_id' => $target->id]);
        $this->assertDatabaseHas('connections', ['sender_id' => $me->id, 'receiver_id' => $other->id]);
    }

    public function test_people_outside_a_posts_audience_cannot_comment_like_or_read_its_comments(): void
    {
        $author = $this->person();
        $friend = $this->person();
        $stranger = $this->person();
        $this->connect($author, $friend);
        $post = Post::create(['user_id' => $author->id, 'description' => 'Connections only', 'visibility' => 'connections', 'who_can_comment' => 'anyone']);

        $this->actingAs($stranger, 'api')->postJson("/api/comment/{$post->id}", ['comment' => 'Hi'])->assertForbidden();
        $this->actingAs($stranger, 'api')->getJson("/api/comment-list/{$post->id}")->assertForbidden();
        $this->actingAs($stranger, 'api')->postJson("/api/toggle-like/{$post->id}")->assertForbidden();

        $this->actingAs($friend, 'api')->postJson("/api/comment/{$post->id}", ['comment' => 'Hi'])->assertOk();
    }

    public function test_a_banned_member_cannot_leave_to_lift_the_ban_or_post_into_the_group(): void
    {
        $creator = $this->person();
        $banned = $this->person();
        $group = $this->group($creator);
        $group->members()->attach($banned->id, ['role' => 'member', 'status' => 'banned']);

        $this->actingAs($banned, 'api')->postJson('/api/group/leave', ['group_id' => $group->id])->assertForbidden();
        $this->assertDatabaseHas('group_users', ['group_id' => $group->id, 'user_id' => $banned->id, 'status' => 'banned']);

        $this->actingAs($banned, 'api')->postJson('/api/posts', [
            'description' => 'Back again',
            'visibility' => 'groups',
            'who_can_comment' => 'anyone',
            'group_ids' => [$group->id],
        ])->assertForbidden();
    }

    public function test_only_admins_invite_when_member_invites_are_off_and_outsiders_never_do(): void
    {
        $creator = $this->person();
        $member = $this->person();
        $outsider = $this->person();
        $friend = $this->person();
        $this->connect($member, $friend);
        $this->connect($outsider, $friend);
        $closed = $this->group($creator, 'public', false);
        $closed->members()->attach($member->id, ['role' => 'member', 'status' => 'active']);
        $open = $this->group($creator, 'public', true);
        $open->members()->attach($member->id, ['role' => 'member', 'status' => 'active']);

        $this->actingAs($member, 'api')->postJson("/api/group-invite-users/{$closed->id}", ['user_ids' => [$friend->id]])->assertForbidden();
        $this->actingAs($outsider, 'api')->postJson("/api/group-invite-users/{$open->id}", ['user_ids' => [$friend->id]])->assertForbidden();
        $this->actingAs($member, 'api')->postJson("/api/group-invite-users/{$open->id}", ['user_ids' => [$friend->id]])->assertSuccessful();
    }

    public function test_a_reply_alert_goes_to_the_real_author_not_a_client_chosen_member(): void
    {
        Notification::fake();
        $author = $this->person();
        $commenter = $this->person();
        $replier = $this->person();
        $victim = $this->person();
        $post = Post::create(['user_id' => $author->id, 'description' => 'Public', 'visibility' => 'public', 'who_can_comment' => 'anyone']);
        $comment = Comment::create(['post_id' => $post->id, 'user_id' => $commenter->id, 'comment' => 'First']);

        $this->actingAs($replier, 'api')->postJson("/api/comment/{$post->id}", [
            'comment' => 'Reply',
            'parent_id' => $comment->id,
            'reply_to_user_id' => $victim->id,
        ])->assertOk();

        Notification::assertNotSentTo($victim, CommentRepliedNotification::class);
        Notification::assertSentTo($commenter, CommentRepliedNotification::class);
        $this->assertSame($commenter->id, (int) Reply::latest('id')->value('reply_to_user_id'));
    }

    public function test_liking_again_after_unliking_does_not_alert_the_author_twice(): void
    {
        Notification::fake();
        $author = $this->person();
        $fan = $this->person();
        $post = Post::create(['user_id' => $author->id, 'description' => 'Public', 'visibility' => 'public', 'who_can_comment' => 'anyone']);

        foreach (range(1, 3) as $round) {
            $this->actingAs($fan, 'api')->postJson("/api/toggle-like/{$post->id}")->assertOk();
            $this->actingAs($fan, 'api')->postJson("/api/toggle-like/{$post->id}")->assertOk();
        }

        Notification::assertSentToTimes($author, PostLikedNotification::class, 1);
    }

    public function test_a_connection_request_email_is_sent_at_most_once_a_week_per_pair(): void
    {
        Notification::fake();
        $sender = $this->person();
        $receiver = $this->person();

        foreach (range(1, 3) as $round) {
            $this->actingAs($sender, 'api')->postJson('/api/connections/request', ['user_id' => $receiver->id])->assertSuccessful();
            $this->actingAs($sender, 'api')->deleteJson("/api/connections/{$receiver->id}/remove")->assertOk();
        }

        Notification::assertSentToTimes($receiver, ConnectionRequestEmailNotification::class, 1);
    }

    public function test_a_single_post_respects_the_authors_activity_privacy(): void
    {
        $hidden = $this->person(['privacy_profile_activity' => 'nobody']);
        $viewer = $this->person();
        $post = Post::create(['user_id' => $hidden->id, 'description' => 'Public but private activity', 'visibility' => 'public', 'who_can_comment' => 'anyone']);

        $this->actingAs($viewer, 'api')->getJson("/api/single-post/{$post->id}")->assertNotFound();
        $this->actingAs($hidden, 'api')->getJson("/api/single-post/{$post->id}")->assertOk();
    }

    public function test_alerts_from_a_suspended_sender_are_hidden_and_connection_counts_skip_them(): void
    {
        $me = $this->person();
        $friend = $this->person();
        $suspended = $this->person();
        $this->connect($me, $friend);
        $this->connect($me, $suspended);
        foreach ([$friend, $suspended] as $sender) {
            $me->notifications()->create([
                'id' => (string) Str::uuid(),
                'type' => PostLikedNotification::class,
                'data' => ['sender_id' => $sender->id, 'sender_name' => 'Someone', 'message' => 'liked your post'],
            ]);
        }
        $suspended->forceFill(['is_suspended' => true])->save();

        $items = $this->actingAs($me, 'api')->getJson('/api/notifications')->assertOk()->json('data');
        $this->assertCount(1, $items);

        $this->actingAs($friend, 'api')->getJson("/api/profile/{$me->id}")
            ->assertOk()
            ->assertJsonPath('data.total_connections', 1);
    }
}
