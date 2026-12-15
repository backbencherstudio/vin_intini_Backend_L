<?php

namespace Tests\Feature\Api;

use App\Models\Group;
use App\Models\Industry;
use App\Models\Post;
use App\Models\PostIndustry;
use App\Models\SavedPost;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Members save posts to read later: another member's, a group's or an industry's, and their own.
 */
class SavedPostTest extends TestCase
{
    use RefreshDatabase;

    private User $member;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);

        $this->member = $this->person();
        $this->author = $this->person();
    }

    private function person(): User
    {
        $user = User::factory()->create(['is_verified' => true]);
        $user->assignRole('user');
        UserProfile::create(['user_id' => $user->id]);

        return $user;
    }

    private function makePost(User $author, string $visibility = 'public', string $text = 'Worth reading'): Post
    {
        return Post::create(['user_id' => $author->id, 'description' => $text, 'visibility' => $visibility]);
    }

    private function toggle(Post|int $post, ?User $as = null)
    {
        $id = $post instanceof Post ? $post->id : $post;

        return $this->actingAs($as ?? $this->member, 'api')->postJson("/api/toggle-save/{$id}");
    }

    /** @return list<int> */
    private function savedIds(?User $as = null, string $query = ''): array
    {
        return $this->actingAs($as ?? $this->member, 'api')
            ->getJson('/api/saved-posts'.$query)
            ->assertOk()
            ->json('data.*.id');
    }

    public function test_a_member_saves_another_members_post_and_removes_it_again(): void
    {
        $post = $this->makePost($this->author);

        $this->toggle($post)->assertOk()->assertJsonPath('data.saved', true);

        $this->actingAs($this->member, 'api')->getJson('/api/saved-posts')
            ->assertOk()
            ->assertJsonPath('data.0.id', $post->id)
            ->assertJsonPath('data.0.saved_by_me', true)
            ->assertJsonPath('data.0.description', 'Worth reading');

        $this->toggle($post)->assertOk()->assertJsonPath('data.saved', false);
        $this->assertSame([], $this->savedIds());
    }

    public function test_saved_posts_are_private_to_the_member_who_saved_them(): void
    {
        $post = $this->makePost($this->author);
        $this->toggle($post)->assertOk();

        $this->assertSame([], $this->savedIds($this->author));
    }

    public function test_a_post_the_member_cannot_open_cannot_be_saved(): void
    {
        // Only for the author's connections, and the member is not one of them.
        $connectionsOnly = $this->makePost($this->author, 'connections');

        $this->toggle($connectionsOnly)->assertNotFound();
        $this->toggle(999999)->assertNotFound();

        $this->assertDatabaseCount('saved_posts', 0);
    }

    public function test_a_group_post_is_saved_and_leaves_the_list_when_the_member_leaves_the_group(): void
    {
        $group = Group::create([
            'name' => 'Brain Talk', 'description' => 'Neuroscience chat', 'industry' => ['Neuroscience'],
            'creator_id' => $this->author->id, 'type' => 'public', 'discoverability' => 'listed',
        ]);
        $group->members()->attach($this->author->id, ['role' => 'admin', 'status' => 'active']);
        $group->members()->attach($this->member->id, ['role' => 'member', 'status' => 'active']);
        $post = $this->makePost($this->author, 'groups', 'Inside the group');
        $post->groups()->attach($group->id);

        $this->toggle($post)->assertOk()->assertJsonPath('data.saved', true);
        $this->assertSame([$post->id], $this->savedIds());

        $group->members()->detach($this->member->id);

        $this->assertSame([], $this->savedIds(), 'a post they can no longer open is left out');
        // Removing it still works.
        $this->toggle($post)->assertOk()->assertJsonPath('data.saved', false);
    }

    public function test_an_industry_post_can_be_saved(): void
    {
        $industry = Industry::create(['created_by' => $this->author->id, 'name' => 'NeuroTech Labs', 'slug' => 'neurotech-labs', 'industry' => 'biotechnology']);
        $post = $this->makePost($this->author, 'public', 'Company news');
        PostIndustry::create(['post_id' => $post->id, 'industry_id' => $industry->id]);

        $this->toggle($post)->assertOk()->assertJsonPath('data.saved', true);

        $this->actingAs($this->member, 'api')->getJson('/api/saved-posts')
            ->assertOk()
            ->assertJsonPath('data.0.id', $post->id)
            ->assertJsonPath('data.0.industry.id', $industry->id);
    }

    public function test_a_member_can_save_their_own_post(): void
    {
        $own = $this->makePost($this->member, 'connections');

        $this->toggle($own)->assertOk()->assertJsonPath('data.saved', true);
        $this->assertSame([$own->id], $this->savedIds());
    }

    public function test_a_post_taken_down_or_deleted_leaves_the_list(): void
    {
        $hidden = $this->makePost($this->author, 'public', 'Taken down later');
        $deleted = $this->makePost($this->author, 'public', 'Deleted later');
        $this->toggle($hidden)->assertOk();
        $this->toggle($deleted)->assertOk();

        DB::table('posts')->where('id', $hidden->id)->update(['hidden_at' => now()]);
        $deleted->delete();

        $this->assertSame([], $this->savedIds());
        $this->assertDatabaseMissing('saved_posts', ['post_id' => $deleted->id]);
    }

    public function test_saved_posts_are_listed_most_recently_saved_first_page_by_page(): void
    {
        $posts = collect(range(1, 3))->map(fn (int $i): Post => $this->makePost($this->author, 'public', "Post {$i}"));
        // Saved in the order 2, 0, 1.
        foreach ([2, 0, 1] as $index) {
            $this->toggle($posts[$index])->assertOk();
        }

        $first = $this->actingAs($this->member, 'api')->getJson('/api/saved-posts?per_page=2')->assertOk();
        $this->assertSame([$posts[1]->id, $posts[0]->id], $first->json('data.*.id'));
        $this->assertTrue($first->json('pagination.has_more_pages'));

        $next = $first->json('pagination.next_cursor');
        $this->assertSame([$posts[2]->id], $this->savedIds(query: "?per_page=2&cursor={$next}"));
    }

    public function test_feeds_say_whether_the_member_saved_each_post(): void
    {
        $saved = $this->makePost($this->author, 'public', 'Saved one');
        $notSaved = $this->makePost($this->author, 'public', 'Not saved');
        $this->toggle($saved)->assertOk();

        $this->actingAs($this->member, 'api')->getJson("/api/single-post/{$saved->id}")
            ->assertOk()
            ->assertJsonPath('data.saved_by_me', true);

        $timeline = collect($this->actingAs($this->member, 'api')->getJson("/api/timeline/{$this->author->id}")->assertOk()->json('data'))
            ->keyBy('id');
        $this->assertTrue($timeline[$saved->id]['saved_by_me']);
        $this->assertFalse($timeline[$notSaved->id]['saved_by_me']);

        $this->assertSame(1, SavedPost::count());
    }
}
