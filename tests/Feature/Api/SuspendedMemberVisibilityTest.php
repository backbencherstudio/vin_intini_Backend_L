<?php

namespace Tests\Feature\Api;

use App\Models\Comment;
use App\Models\Connection;
use App\Models\Conversation;
use App\Models\Education;
use App\Models\Group;
use App\Models\Institution;
use App\Models\Post;
use App\Models\User;
use App\Models\UserFollow;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SuspendedMemberVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private User $viewer;

    private User $suspended;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);

        $this->viewer = $this->makeMember('Viewer', 'Person');
        $this->suspended = $this->makeMember('Hidden', 'Member');
    }

    public function test_suspended_authors_post_is_missing_from_the_newsfeed(): void
    {
        $this->connect($this->viewer, $this->suspended);
        Post::create(['user_id' => $this->suspended->id, 'description' => 'Hidden post', 'visibility' => 'public']);

        $this->actingAs($this->viewer, 'api')
            ->getJson('/api/newsfeed')
            ->assertOk()
            ->assertJsonFragment(['description' => 'Hidden post']);

        $this->suspend($this->suspended);

        $this->actingAs($this->viewer, 'api')
            ->getJson('/api/newsfeed')
            ->assertOk()
            ->assertJsonMissing(['description' => 'Hidden post']);
    }

    public function test_suspended_members_timeline_and_profile_are_not_available(): void
    {
        Post::create(['user_id' => $this->suspended->id, 'description' => 'Hidden post', 'visibility' => 'public']);
        $this->suspend($this->suspended);

        $this->actingAs($this->viewer, 'api')
            ->getJson("/api/timeline/{$this->suspended->username}")
            ->assertNotFound()
            ->assertJsonMissing(['description' => 'Hidden post']);

        $this->actingAs($this->viewer, 'api')
            ->getJson("/api/profile/{$this->suspended->username}")
            ->assertNotFound();
    }

    public function test_suspended_members_comment_is_missing_from_the_comment_list(): void
    {
        $post = Post::create(['user_id' => $this->viewer->id, 'description' => 'My post', 'visibility' => 'public']);
        Comment::create(['post_id' => $post->id, 'user_id' => $this->suspended->id, 'comment' => 'Hidden comment']);
        Comment::create(['post_id' => $post->id, 'user_id' => $this->viewer->id, 'comment' => 'Visible comment']);

        $this->suspend($this->suspended);

        $this->actingAs($this->viewer, 'api')
            ->getJson("/api/comment-list/{$post->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.comment', 'Visible comment');
    }

    public function test_suspended_member_is_missing_from_suggestions_and_people_search(): void
    {
        $this->actingAs($this->viewer, 'api')
            ->getJson('/api/connections/suggestions?search=Hidden')
            ->assertOk()
            ->assertJsonPath('data.0.user.id', $this->suspended->id);

        $this->suspend($this->suspended);

        $this->actingAs($this->viewer, 'api')
            ->getJson('/api/connections/suggestions?search=Hidden')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($this->viewer, 'api')
            ->getJson('/api/connections/suggestions')
            ->assertOk()
            ->assertJsonMissing(['id' => $this->suspended->id, 'username' => $this->suspended->username]);
    }

    public function test_suspended_member_is_missing_from_the_followers_list(): void
    {
        UserFollow::create(['follower_id' => $this->suspended->id, 'following_id' => $this->viewer->id]);
        $this->suspend($this->suspended);

        $this->actingAs($this->viewer, 'api')
            ->getJson('/api/connections/followers')
            ->assertOk()
            ->assertJsonPath('total_followers', 0)
            ->assertJsonCount(0, 'data');
    }

    public function test_messaging_a_suspended_member_is_refused(): void
    {
        Notification::fake();
        $this->connect($this->viewer, $this->suspended);
        $conversation = Conversation::betweenUsers($this->viewer->id, $this->suspended->id);

        $this->suspend($this->suspended);

        $this->actingAs($this->viewer, 'api')
            ->postJson("/api/conversations/{$conversation->id}/messages", [
                'type' => 'text',
                'message' => 'Hello?',
            ])
            ->assertForbidden()
            ->assertJsonPath('message', 'This member is not available.');

        $this->assertDatabaseMissing('messages', ['conversation_id' => $conversation->id]);

        $this->actingAs($this->viewer, 'api')
            ->postJson("/api/conversations/with/{$this->suspended->id}")
            ->assertForbidden()
            ->assertJsonPath('message', 'This member is not available.');
    }

    public function test_group_stays_for_members_but_hides_its_suspended_creator(): void
    {
        $group = Group::create([
            'name' => 'Kept Group',
            'description' => 'Still used by its members',
            'industry' => ['Technology'],
            'creator_id' => $this->suspended->id,
            'type' => 'public',
            'discoverability' => 'listed',
        ]);
        $group->members()->attach($this->viewer->id, ['role' => 'member', 'status' => 'active']);

        $this->suspend($this->suspended);

        $this->actingAs($this->viewer, 'api')
            ->getJson("/api/group-show/{$group->id}")
            ->assertOk()
            ->assertJsonPath('data.group.name', 'Kept Group')
            ->assertJsonPath('data.group.creator', null)
            ->assertJsonMissing(['first_name' => 'Hidden']);
    }

    private function suspend(User $user): void
    {
        $user->forceFill(['is_suspended' => true, 'suspended_at' => now()])->save();
    }

    private function connect(User $first, User $second): void
    {
        Connection::create([
            'sender_id' => $first->id,
            'receiver_id' => $second->id,
            'status' => Connection::STATUS_ACCEPTED,
            'responded_at' => now(),
        ]);

        UserFollow::create(['follower_id' => $first->id, 'following_id' => $second->id]);
        UserFollow::create(['follower_id' => $second->id, 'following_id' => $first->id]);
    }

    private function makeMember(string $firstName, string $lastName): User
    {
        $user = User::factory()->create([
            'is_verified' => true,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'username' => strtolower($firstName).'-'.fake()->unique()->numberBetween(1000, 9999),
            'title' => 'Researcher',
            'profile_image' => 'profile_photos/test.jpg',
        ]);
        $user->assignRole('user');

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
