<?php

declare(strict_types=1);

use App\Models\Comment;
use App\Models\CommentLike;
use App\Models\Connection;
use App\Models\Post;
use App\Models\PostLike;
use App\Models\Reply;
use App\Models\ReplyLike;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

test('liked list endpoints return headline, self flag, relationship status, and support search', function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);

    $viewer = User::factory()->create([
        'first_name' => 'Niaz',
        'last_name' => 'Ahmed',
        'title' => 'Software Engineer',
        'is_verified' => true,
    ]);
    $viewer->assignRole('user');
    UserProfile::create([
        'user_id' => $viewer->id,
        'country' => 'United States',
    ]);

    $connectedUser = User::factory()->create([
        'first_name' => 'David',
        'last_name' => 'Chen',
        'title' => 'Computational Neuroscientist',
        'is_verified' => true,
    ]);

    $pendingUser = User::factory()->create([
        'first_name' => 'Sarah',
        'last_name' => 'Miller',
        'title' => null,
        'is_verified' => true,
    ]);
    UserProfile::create([
        'user_id' => $pendingUser->id,
        'country' => 'United States',
        'profession' => ['Clinical Psychologist'],
    ]);

    $strangerUser = User::factory()->create([
        'first_name' => 'Alex',
        'last_name' => 'Rivera',
        'title' => 'Psychiatry Resident',
        'is_verified' => true,
    ]);

    Connection::create([
        'sender_id' => $viewer->id,
        'receiver_id' => $connectedUser->id,
        'status' => Connection::STATUS_ACCEPTED,
    ]);

    Connection::create([
        'sender_id' => $viewer->id,
        'receiver_id' => $pendingUser->id,
        'status' => Connection::STATUS_PENDING,
    ]);

    $post = Post::create([
        'user_id' => $viewer->id,
        'description' => 'Test post for like list',
        'visibility' => 'public',
        'total_like' => 4,
    ]);

    PostLike::create(['post_id' => $post->id, 'user_id' => $viewer->id]);
    PostLike::create(['post_id' => $post->id, 'user_id' => $connectedUser->id]);
    PostLike::create(['post_id' => $post->id, 'user_id' => $pendingUser->id]);
    PostLike::create(['post_id' => $post->id, 'user_id' => $strangerUser->id]);

    $response = $this->actingAs($viewer, 'api')
        ->getJson("/api/liked-list/{$post->id}?per_page=10")
        ->assertOk()
        ->assertJsonPath('status', true)
        ->assertJsonPath('pagination.total', 4);

    $items = collect($response->json('data'))->keyBy('id');

    expect($items[$viewer->id]['is_self'])->toBeTrue();
    expect($items[$viewer->id]['relationship_status'])->toBe('self');
    expect($items[$viewer->id]['title'])->toBe('Software Engineer');

    expect($items[$connectedUser->id]['relationship_status'])->toBe('connected');
    expect($items[$connectedUser->id]['title'])->toBe('Computational Neuroscientist');

    expect($items[$pendingUser->id]['relationship_status'])->toBe('pending');
    expect($items[$pendingUser->id]['title'])->toBe('Clinical Psychologist');

    expect($items[$strangerUser->id]['relationship_status'])->toBe('not_connected');
    expect($items[$strangerUser->id]['title'])->toBe('Psychiatry Resident');

    $this->actingAs($viewer, 'api')
        ->getJson("/api/liked-list/{$post->id}?search=David")
        ->assertOk()
        ->assertJsonPath('pagination.total', 1)
        ->assertJsonPath('data.0.id', $connectedUser->id);

    $comment = Comment::create([
        'post_id' => $post->id,
        'user_id' => $viewer->id,
        'comment' => 'Great post',
    ]);
    CommentLike::create(['comment_id' => $comment->id, 'user_id' => $connectedUser->id]);

    $this->actingAs($viewer, 'api')
        ->getJson("/api/comment-liked-list/{$comment->id}")
        ->assertOk()
        ->assertJsonPath('pagination.total', 1)
        ->assertJsonPath('data.0.relationship_status', 'connected');

    $reply = Reply::create([
        'post_id' => $post->id,
        'comment_id' => $comment->id,
        'user_id' => $connectedUser->id,
        'reply' => 'Thanks!',
    ]);
    ReplyLike::create(['reply_id' => $reply->id, 'user_id' => $strangerUser->id]);

    $this->actingAs($viewer, 'api')
        ->getJson("/api/reply-liked-list/{$reply->id}")
        ->assertOk()
        ->assertJsonPath('pagination.total', 1)
        ->assertJsonPath('data.0.relationship_status', 'not_connected');
});

test('the viewer\'s own like heads every liked list, even when they liked first', function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);

    $viewer = User::factory()->create(['is_verified' => true]);
    $viewer->assignRole('user');
    $others = User::factory()->count(3)->create(['is_verified' => true]);
    $others[0]->assignRole('user');
    foreach ([$viewer, $others[0]] as $member) {
        UserProfile::create(['user_id' => $member->id, 'country' => 'United States']);
    }

    $post = Post::create(['user_id' => $others[0]->id, 'description' => 'Order check', 'visibility' => 'public']);
    $comment = Comment::create(['post_id' => $post->id, 'user_id' => $others[0]->id, 'comment' => 'Nice']);
    $reply = Reply::create(['post_id' => $post->id, 'comment_id' => $comment->id, 'user_id' => $others[0]->id, 'reply' => 'Thanks']);

    // The viewer likes first, so newest-first alone would put them last.
    $this->travelTo(now()->subHour());
    PostLike::create(['post_id' => $post->id, 'user_id' => $viewer->id]);
    CommentLike::create(['comment_id' => $comment->id, 'user_id' => $viewer->id]);
    ReplyLike::create(['reply_id' => $reply->id, 'user_id' => $viewer->id]);
    $this->travelBack();

    foreach ($others as $other) {
        PostLike::create(['post_id' => $post->id, 'user_id' => $other->id]);
        CommentLike::create(['comment_id' => $comment->id, 'user_id' => $other->id]);
        ReplyLike::create(['reply_id' => $reply->id, 'user_id' => $other->id]);
    }

    $urls = [
        "/api/liked-list/{$post->id}",
        "/api/comment-liked-list/{$comment->id}",
        "/api/reply-liked-list/{$reply->id}",
    ];

    foreach ($urls as $url) {
        $this->actingAs($viewer, 'api')
            ->getJson("{$url}?per_page=2")
            ->assertOk()
            ->assertJsonPath('data.0.id', $viewer->id)
            ->assertJsonPath('data.0.is_self', true)
            ->assertJsonPath('data.1.id', $others[2]->id);

        $pageTwo = $this->actingAs($viewer, 'api')
            ->getJson("{$url}?per_page=2&page=2")
            ->assertOk()
            ->json('data');

        expect(collect($pageTwo)->pluck('id')->all())->toBe([$others[1]->id, $others[0]->id]);
    }

    // Someone else sees plain newest-first, with the viewer last.
    $this->actingAs($others[0], 'api')
        ->getJson("/api/liked-list/{$post->id}?per_page=10")
        ->assertOk()
        ->assertJsonPath('data.0.id', $others[0]->id)
        ->assertJsonPath('data.3.id', $viewer->id);
});
