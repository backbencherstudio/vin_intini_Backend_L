<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Models\Comment;
use App\Models\Group;
use App\Models\Industry;
use App\Models\Post;
use App\Models\PostIndustry;
use App\Models\PostMedia;
use App\Models\Reply;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\UserReport;
use App\Notifications\CommentModeratedNotification;
use App\Notifications\PostModeratedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PostManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Notification::fake();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $adminRole = Role::create(['name' => 'admin', 'guard_name' => 'api']);
        Role::create(['name' => 'user', 'guard_name' => 'api']);

        $this->admin = User::factory()->create(['first_name' => 'Super', 'last_name' => 'Admin']);
        $this->admin->assignRole($adminRole);

        $this->author = User::factory()->create(['first_name' => 'Alice', 'last_name' => 'Author']);
        $this->author->assignRole('user');
    }

    public function test_non_admin_cannot_access_post_management(): void
    {
        $this->getJson('/api/admin/posts')->assertUnauthorized();

        $this->actingAs($this->author, 'api')
            ->getJson('/api/admin/posts')
            ->assertForbidden();
    }

    public function test_admin_lists_every_post_type_with_filters_and_summary(): void
    {
        $userPost = $this->makePost(['description' => 'Personal update about neuroscience']);
        $groupPost = $this->makeGroupPost('Group discussion');
        $companyPost = $this->makeCompanyPost('Company launch announcement');
        $hiddenPost = $this->makePost(['description' => 'Already hidden', 'hidden_at' => now(), 'hidden_by' => $this->admin->id]);

        $response = $this->actingAs($this->admin, 'api')->getJson('/api/admin/posts');

        $response->assertOk()
            ->assertJsonPath('pagination.total', 4)
            ->assertJsonPath('summary.total_posts', 4)
            ->assertJsonPath('summary.hidden_posts', 1)
            ->assertJsonPath('summary.user_posts', 2)
            ->assertJsonPath('summary.group_posts', 1)
            ->assertJsonPath('summary.company_posts', 1);

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/posts?type=company')
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $companyPost->id)
            ->assertJsonPath('data.0.type', 'company')
            ->assertJsonPath('data.0.industry.name', 'Acme Neuro');

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/posts?type=group')
            ->assertOk()
            ->assertJsonPath('data.0.id', $groupPost->id)
            ->assertJsonPath('data.0.group.name', 'Neuro Circle');

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/posts?status=hidden')
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $hiddenPost->id)
            ->assertJsonPath('data.0.status', 'hidden');

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/posts?search=neuroscience')
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $userPost->id);
    }

    public function test_hiding_a_post_removes_it_from_the_platform_and_resolves_open_reports(): void
    {
        $post = $this->makePost(['description' => 'Spammy content']);
        $report = $this->reportPost($post);

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/posts/{$post->id}/hide", ['reason' => 'Spam'])
            ->assertOk()
            ->assertJsonPath('data.status', 'hidden')
            ->assertJsonPath('data.hidden_reason', 'Spam')
            ->assertJsonPath('data.hidden_by.id', $this->admin->id);

        $this->assertNull(Post::find($post->id));
        $this->assertNotNull(Post::withModerated()->find($post->id));

        $this->assertSame(0, $this->author->posts()->count());

        $report->refresh();
        $this->assertSame(UserReport::STATUS_RESOLVED, $report->status);
        $this->assertSame(UserReport::ACTION_REMOVE_CONTENT, $report->moderation_action);
        $this->assertSame($this->admin->id, (int) $report->reviewed_by);

        Notification::assertSentTo(
            $this->author,
            PostModeratedNotification::class,
            fn (PostModeratedNotification $n): bool => $n->action === PostModeratedNotification::ACTION_HIDDEN && $n->reason === 'Spam',
        );
    }

    public function test_moderation_notification_identifies_a_caption_less_post_and_carries_the_reason(): void
    {
        $post = $this->makeCompanyPost('');
        $post->forceFill(['description' => null])->save();
        PostMedia::create(['post_id' => $post->id, 'file_path' => 'posts/leaf.jpg', 'type' => 'image', 'order' => 0]);

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/posts/{$post->id}/hide", ['reason' => 'Nudity or sexual content'])
            ->assertOk();

        Notification::assertSentTo(
            $this->author,
            PostModeratedNotification::class,
            function (PostModeratedNotification $notification): bool {
                $data = $notification->toArray($this->author);

                return str_contains($data['message'], 'photo post from')
                    && str_contains($data['message'], 'on Acme Neuro')
                    && $data['reason'] === 'Nudity or sexual content'
                    && $data['description'] === 'Reason: Nudity or sexual content'
                    && str_ends_with((string) $data['post_preview']['thumbnail_url'], 'posts/leaf.jpg')
                    && $data['action_url'] === "/mu/moderated-posts?post={$notification->postId}";
            },
        );
    }

    public function test_author_can_review_their_own_hidden_posts_but_nobody_else_can(): void
    {
        UserProfile::create(['user_id' => $this->author->id]);
        $hidden = $this->makePost(['description' => 'My hidden thoughts', 'hidden_at' => now(), 'hidden_by' => $this->admin->id, 'hidden_reason' => 'Spam']);
        $visible = $this->makePost(['description' => 'Still live']);

        $this->actingAs($this->author, 'api')
            ->getJson('/api/my-moderated-posts')
            ->assertOk()
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $hidden->id)
            ->assertJsonPath('data.0.description', 'My hidden thoughts')
            ->assertJsonPath('data.0.hidden_reason', 'Spam');

        $this->actingAs($this->author, 'api')
            ->getJson("/api/my-moderated-posts/{$hidden->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $hidden->id);

        $this->actingAs($this->author, 'api')
            ->getJson("/api/my-moderated-posts/{$visible->id}")
            ->assertNotFound();

        $stranger = User::factory()->create();
        $stranger->assignRole('user');
        UserProfile::create(['user_id' => $stranger->id]);

        $this->actingAs($stranger, 'api')
            ->getJson("/api/my-moderated-posts/{$hidden->id}")
            ->assertNotFound();

        $this->actingAs($stranger, 'api')
            ->getJson('/api/my-moderated-posts')
            ->assertOk()
            ->assertJsonPath('pagination.total', 0);
    }

    public function test_rich_text_captions_produce_plain_text_excerpts(): void
    {
        $post = $this->makePost(['description' => '<p>It&#039;s &amp; fine</p><p>Second&nbsp;line</p>']);

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/posts/{$post->id}")
            ->assertOk()
            ->assertJsonPath('data.excerpt', "It's & fine Second line");
    }

    public function test_hiding_requires_a_reason_and_cannot_hide_twice(): void
    {
        $post = $this->makePost();

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/posts/{$post->id}/hide")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/posts/{$post->id}/hide", ['reason' => 'Spam'])->assertOk();

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/posts/{$post->id}/hide", ['reason' => 'Spam'])
            ->assertUnprocessable();
    }

    public function test_restoring_a_hidden_post_makes_it_visible_again(): void
    {
        $post = $this->makePost(['hidden_at' => now(), 'hidden_by' => $this->admin->id, 'hidden_reason' => 'Spam']);

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/posts/{$post->id}/restore", ['notify_author' => false])
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.hidden_reason', null);

        $this->assertNotNull(Post::find($post->id));
        Notification::assertNothingSent();
    }

    public function test_admin_cannot_edit_the_caption(): void
    {
        $post = $this->makePost(['description' => 'Original words']);

        $this->actingAs($this->admin, 'api')
            ->patchJson("/api/admin/posts/{$post->id}", [
                'description' => 'Words the author never wrote',
                'who_can_comment' => 'no_one',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('description');

        $this->assertSame('Original words', $post->fresh()->description);
        $this->assertSame('anyone', $post->fresh()->who_can_comment);
    }

    public function test_admin_can_change_settings_within_post_type_rules_and_author_is_notified(): void
    {
        $post = $this->makePost(['visibility' => 'public']);
        $companyPost = $this->makeCompanyPost('Company post');

        $this->actingAs($this->admin, 'api')
            ->patchJson("/api/admin/posts/{$post->id}", [
                'visibility' => 'connections',
                'who_can_comment' => 'no_one',
                'reason' => 'Heated discussion',
            ])
            ->assertOk()
            ->assertJsonPath('data.visibility', 'connections')
            ->assertJsonPath('data.who_can_comment', 'no_one');

        Notification::assertSentTo(
            $this->author,
            PostModeratedNotification::class,
            function (PostModeratedNotification $notification): bool {
                $data = $notification->toArray($this->author);

                return $notification->action === PostModeratedNotification::ACTION_SETTINGS_CHANGED
                    && str_contains($data['message'], 'comments are now turned off')
                    && str_contains($data['message'], 'the audience is now Connections only')
                    && $data['reason'] === 'Heated discussion';
            },
        );

        $this->actingAs($this->admin, 'api')
            ->patchJson("/api/admin/posts/{$post->id}", ['who_can_comment' => 'no_one'])
            ->assertOk()
            ->assertJsonPath('message', 'No settings were changed.');

        Notification::assertSentToTimes($this->author, PostModeratedNotification::class, 1);

        $this->actingAs($this->admin, 'api')
            ->patchJson("/api/admin/posts/{$post->id}", ['visibility' => 'followers'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('visibility');

        $this->actingAs($this->admin, 'api')
            ->patchJson("/api/admin/posts/{$companyPost->id}", ['visibility' => 'followers'])
            ->assertOk()
            ->assertJsonPath('data.visibility', 'followers');
    }

    public function test_deleting_a_post_removes_media_comments_and_notifies_author(): void
    {
        $post = $this->makePost();
        Storage::disk('public')->put('posts/photo.jpg', 'image');
        PostMedia::create(['post_id' => $post->id, 'file_path' => 'posts/photo.jpg', 'type' => 'image', 'order' => 0]);
        $comment = Comment::create(['post_id' => $post->id, 'user_id' => $this->author->id, 'comment' => 'Nice']);
        Reply::create(['post_id' => $post->id, 'comment_id' => $comment->id, 'user_id' => $this->author->id, 'reply' => 'Thanks']);
        $report = $this->reportPost($post);

        $this->actingAs($this->admin, 'api')
            ->deleteJson("/api/admin/posts/{$post->id}", ['reason' => 'Graphic content'])
            ->assertOk();

        $this->assertNull(Post::withModerated()->find($post->id));
        $this->assertSame(0, Comment::count());
        $this->assertSame(0, Reply::count());
        $this->assertSame(0, PostMedia::count());
        Storage::disk('public')->assertMissing('posts/photo.jpg');
        $this->assertSame(UserReport::STATUS_RESOLVED, $report->refresh()->status);

        Notification::assertSentTo(
            $this->author,
            PostModeratedNotification::class,
            fn (PostModeratedNotification $n): bool => $n->action === PostModeratedNotification::ACTION_DELETED,
        );
    }

    public function test_bulk_actions_report_processed_and_skipped_posts(): void
    {
        $first = $this->makePost();
        $second = $this->makePost();
        $alreadyHidden = $this->makePost(['hidden_at' => now()]);

        $this->actingAs($this->admin, 'api')
            ->postJson('/api/admin/posts/bulk', [
                'action' => 'hide',
                'post_ids' => [$first->id, $second->id, $alreadyHidden->id],
                'reason' => 'Coordinated spam',
            ])
            ->assertOk()
            ->assertJsonPath('data.processed', 2)
            ->assertJsonPath('data.skipped', 1);

        $this->assertSame(3, Post::withModerated()->whereNotNull('hidden_at')->count());

        $this->actingAs($this->admin, 'api')
            ->postJson('/api/admin/posts/bulk', ['action' => 'hide', 'post_ids' => [$first->id]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');

        $this->actingAs($this->admin, 'api')
            ->postJson('/api/admin/posts/bulk', ['action' => 'delete', 'post_ids' => [$first->id, $second->id]])
            ->assertOk()
            ->assertJsonPath('data.processed', 2);

        $this->assertSame(1, Post::withModerated()->count());
    }

    public function test_admin_can_review_and_remove_comments_and_replies(): void
    {
        $post = $this->makePost(['total_comment' => 2]);
        $keep = Comment::create(['post_id' => $post->id, 'user_id' => $this->author->id, 'comment' => 'Helpful']);
        $abusive = Comment::create(['post_id' => $post->id, 'user_id' => $this->author->id, 'comment' => 'Abusive', 'reply_count' => 1]);
        $replier = User::factory()->create(['first_name' => 'Rob', 'last_name' => 'Replier', 'username' => 'rob-replier']);
        $reply = Reply::create([
            'post_id' => $post->id,
            'comment_id' => $keep->id,
            'user_id' => $replier->id,
            'reply_to_user_id' => $this->author->id,
            'reply' => 'Rude reply',
        ]);
        $keep->update(['reply_count' => 1]);

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/posts/{$post->id}/comments")
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('summary.total_comments', 2)
            ->assertJsonPath('summary.total_replies', 1)
            ->assertJsonPath('data.1.replies.0.body', 'Rude reply')
            ->assertJsonPath('data.1.replies.0.author.user_id', $replier->id)
            ->assertJsonPath('data.1.replies.0.reply_to_user.id', $this->author->id)
            ->assertJsonPath('data.1.replies.0.reply_to_user.name', 'Alice Author');

        $this->actingAs($this->admin, 'api')
            ->deleteJson("/api/admin/posts/comments/{$abusive->id}", ['notify_author' => false])
            ->assertOk();
        $this->actingAs($this->admin, 'api')
            ->deleteJson("/api/admin/posts/replies/{$reply->id}", ['reason' => 'Harassment'])
            ->assertOk();

        $this->assertNull(Comment::find($abusive->id));
        $this->assertNull(Reply::find($reply->id));
        $this->assertSame(1, (int) $post->fresh()->total_comment);
        $this->assertSame(0, (int) $keep->fresh()->reply_count);

        Notification::assertNotSentTo($this->author, CommentModeratedNotification::class);
        Notification::assertSentTo(
            $replier,
            CommentModeratedNotification::class,
            function (CommentModeratedNotification $notification) use ($replier, $post): bool {
                $data = $notification->toArray($replier);

                return str_contains($data['message'], 'reply "Rude reply"')
                    && str_contains($data['message'], 'Reason: Harassment')
                    && $data['action_url'] === "/mu/post/{$post->id}";
            },
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makePost(array $attributes = []): Post
    {
        $post = Post::create([
            'user_id' => $this->author->id,
            'description' => $attributes['description'] ?? 'A regular post',
            'visibility' => $attributes['visibility'] ?? 'public',
            'who_can_comment' => 'anyone',
            'total_comment' => $attributes['total_comment'] ?? 0,
        ]);

        $moderation = array_intersect_key($attributes, array_flip(['hidden_at', 'hidden_by', 'hidden_reason']));
        if ($moderation !== []) {
            $post->forceFill($moderation)->save();
        }

        return $post;
    }

    private function makeGroupPost(string $description): Post
    {
        $group = Group::forceCreate(['name' => 'Neuro Circle', 'description' => 'Neuroscience peers', 'creator_id' => $this->author->id]);
        $post = $this->makePost(['description' => $description, 'visibility' => 'groups']);
        $post->groups()->attach($group->id);

        return $post;
    }

    private function makeCompanyPost(string $description): Post
    {
        $industry = Industry::create([
            'created_by' => $this->author->id,
            'name' => 'Acme Neuro',
            'slug' => 'acme-neuro',
            'industry' => 'biotechnology',
        ]);
        $post = $this->makePost(['description' => $description]);
        PostIndustry::create(['post_id' => $post->id, 'industry_id' => $industry->id]);

        return $post;
    }

    private function reportPost(Post $post): UserReport
    {
        $reporter = User::factory()->create();

        return UserReport::create([
            'reporter_id' => $reporter->id,
            'reported_user_id' => $post->user_id,
            'reportable_type' => UserReport::TYPE_POST,
            'reportable_id' => $post->id,
            'reason' => 'spam',
            'details' => 'Looks like spam',
            'status' => UserReport::STATUS_PENDING,
        ]);
    }
}
