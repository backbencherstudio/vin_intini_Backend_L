<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Models\Comment;
use App\Models\Connection;
use App\Models\Conversation;
use App\Models\LoginActivity;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\UserBlock;
use App\Models\UserReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class UserInsightsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $adminRole = Role::create(['name' => 'admin', 'guard_name' => 'api']);
        Role::create(['name' => 'user', 'guard_name' => 'api']);

        $this->admin = User::factory()->create();
        $this->admin->assignRole($adminRole);

        $this->member = User::factory()->create(['first_name' => 'Mia', 'last_name' => 'Member']);
        $this->member->assignRole('user');
    }

    public function test_only_admins_can_read_user_insights(): void
    {
        $this->getJson("/api/admin/user-manage/users/{$this->member->id}/insights/posts")->assertUnauthorized();

        $this->actingAs($this->member, 'api')
            ->getJson("/api/admin/user-manage/users/{$this->member->id}/insights/posts")
            ->assertForbidden();
    }

    public function test_unknown_sections_are_rejected(): void
    {
        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/users/{$this->member->id}/insights/messages")
            ->assertNotFound();
    }

    public function test_posts_include_hidden_ones_and_paginate(): void
    {
        $visible = Post::create(['user_id' => $this->member->id, 'description' => '<p>Visible</p>', 'visibility' => 'public']);
        $hidden = Post::create(['user_id' => $this->member->id, 'description' => 'Taken down', 'visibility' => 'public']);
        $hidden->forceFill(['hidden_at' => now(), 'hidden_reason' => 'Spam'])->save();

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/users/{$this->member->id}/insights/posts?per_page=1")
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('pagination.last_page', 2)
            ->assertJsonPath('data.0.id', $hidden->id)
            ->assertJsonPath('data.0.status', 'hidden')
            ->assertJsonPath('data.0.hidden_reason', 'Spam');

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/users/{$this->member->id}/insights/posts?per_page=1&page=2")
            ->assertOk()
            ->assertJsonPath('data.0.id', $visible->id)
            ->assertJsonPath('data.0.excerpt', 'Visible');
    }

    public function test_comments_link_back_to_their_post(): void
    {
        $post = Post::create(['user_id' => $this->admin->id, 'description' => 'Admin post', 'visibility' => 'public']);
        Comment::create(['post_id' => $post->id, 'user_id' => $this->member->id, 'comment' => 'Nice one']);

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/users/{$this->member->id}/insights/comments")
            ->assertOk()
            ->assertJsonPath('data.0.body', 'Nice one')
            ->assertJsonPath('data.0.post.id', $post->id)
            ->assertJsonPath('data.0.post.excerpt', 'Admin post');
    }

    public function test_connections_can_be_filtered_by_state(): void
    {
        $friend = User::factory()->create();
        $requester = User::factory()->create();
        Connection::create(['sender_id' => $this->member->id, 'receiver_id' => $friend->id, 'status' => Connection::STATUS_ACCEPTED]);
        Connection::create(['sender_id' => $requester->id, 'receiver_id' => $this->member->id, 'status' => Connection::STATUS_PENDING]);

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/users/{$this->member->id}/insights/connections")
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.person.id', $friend->id)
            ->assertJsonPath('data.0.direction', 'sent');

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/users/{$this->member->id}/insights/connections?status=pending_received")
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.person.id', $requester->id);
    }

    public function test_blocks_and_reports_are_shown_in_both_directions(): void
    {
        $other = User::factory()->create();
        UserBlock::create(['blocker_id' => $other->id, 'blocked_id' => $this->member->id]);
        UserReport::create([
            'reporter_id' => $other->id,
            'reported_user_id' => $this->member->id,
            'reportable_type' => UserReport::TYPE_USER,
            'reportable_id' => $this->member->id,
            'reason' => 'harassment',
            'status' => UserReport::STATUS_PENDING,
        ]);

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/users/{$this->member->id}/insights/blocks")
            ->assertOk()
            ->assertJsonPath('pagination.total', 0);

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/users/{$this->member->id}/insights/blocks?direction=of_user")
            ->assertOk()
            ->assertJsonPath('data.0.person.id', $other->id)
            ->assertJsonPath('data.0.direction', 'blocked_this_user');

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/users/{$this->member->id}/insights/reports_against")
            ->assertOk()
            ->assertJsonPath('data.0.person.id', $other->id)
            ->assertJsonPath('data.0.reason', UserReport::REASON_LABELS['harassment']);

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/users/{$other->id}/insights/reports_filed")
            ->assertOk()
            ->assertJsonPath('data.0.person.id', $this->member->id);
    }

    public function test_reports_can_be_filtered_to_open_or_closed(): void
    {
        $other = User::factory()->create();
        $report = fn (string $status) => UserReport::create([
            'reporter_id' => $other->id,
            'reported_user_id' => $this->member->id,
            'reportable_type' => UserReport::TYPE_USER,
            'reportable_id' => $this->member->id,
            'reason' => 'spam',
            'status' => $status,
        ]);
        $pending = $report(UserReport::STATUS_PENDING);
        $reviewed = $report(UserReport::STATUS_REVIEWED);
        $resolved = $report(UserReport::STATUS_RESOLVED);
        $report(UserReport::STATUS_DISMISSED);

        $open = $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/users/{$this->member->id}/insights/reports_against?state=open")
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('data.0.is_open', true);
        $this->assertEqualsCanonicalizing([$pending->id, $reviewed->id], array_column($open->json('data'), 'id'));

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/users/{$this->member->id}/insights/reports_against?state=closed")
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('data.1.id', $resolved->id)
            ->assertJsonPath('data.1.is_open', false);

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/users/{$this->member->id}/insights/reports_against")
            ->assertOk()
            ->assertJsonPath('pagination.total', 4);
    }

    public function test_login_history_is_listed_newest_first(): void
    {
        LoginActivity::create(['user_id' => $this->member->id, 'token_id' => 'old', 'device' => 'Android', 'ip_address' => '10.0.0.1', 'login_at' => now()->subDays(3)]);
        LoginActivity::create(['user_id' => $this->member->id, 'token_id' => 'new', 'device' => 'iPhone', 'ip_address' => '10.0.0.2', 'login_at' => now()]);

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/users/{$this->member->id}/insights/logins")
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('data.0.device', 'iPhone')
            ->assertJsonPath('data.0.ip_address', '10.0.0.2');
    }

    public function test_user_details_include_security_messaging_and_section_totals(): void
    {
        SocialAccount::create(['user_id' => $this->member->id, 'provider' => 'google', 'provider_id' => 'g-1']);
        $peer = User::factory()->create();
        $conversation = Conversation::betweenUsers($this->member->id, $peer->id);
        $conversation->messages()->create(['sender_id' => $this->member->id, 'type' => 'text', 'message' => 'private words']);
        Post::create(['user_id' => $this->member->id, 'description' => 'Hello', 'visibility' => 'public']);

        $response = $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/users/{$this->member->id}")
            ->assertOk()
            ->assertJsonPath('data.security.linked_accounts.0', 'google')
            ->assertJsonPath('data.security.two_factor_enabled', false)
            ->assertJsonPath('data.messaging.conversations', 1)
            ->assertJsonPath('data.messaging.messages_sent', 1)
            ->assertJsonPath('data.counts.posts', 1)
            ->assertJsonPath('data.counts.reports_against', 0);

        $this->assertStringNotContainsString('private words', $response->getContent());
    }
}
