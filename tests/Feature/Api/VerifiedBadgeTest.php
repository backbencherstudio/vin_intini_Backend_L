<?php

namespace Tests\Feature\Api;

use App\Enums\PlanType;
use App\Models\Comment;
use App\Models\Industry;
use App\Models\Plan;
use App\Models\Post;
use App\Models\PostIndustry;
use App\Models\PostLike;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The verified badge follows the plan: members on an active plan, and industry pages
 * whose owner is on one, carry it wherever their name is shown. When the plan ends the
 * badge goes, for industry owners and their pages too.
 */
class VerifiedBadgeTest extends TestCase
{
    use RefreshDatabase;

    private User $viewer;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);

        $this->plan = Plan::create([
            'name' => 'Premium', 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'plan_type' => PlanType::PREMIUM, 'features' => [],
        ]);
        $this->viewer = $this->person();
    }

    private function person(): User
    {
        $user = User::factory()->create(['is_verified' => true]);
        $user->assignRole('user');
        UserProfile::create(['user_id' => $user->id]);

        return $user;
    }

    private function subscribe(User $user, string $status = 'active', ?string $periodEnd = '+1 month'): Subscription
    {
        return Subscription::create([
            'user_id' => $user->id, 'plan_id' => $this->plan->id, 'status' => $status, 'platform' => 'stripe',
            'provider_subscription_id' => 'sub_'.$user->id, 'cancel_at_period_end' => false,
            'current_period_end' => $periodEnd ? now()->modify($periodEnd) : null,
        ]);
    }

    private function industryOf(User $owner): Industry
    {
        return Industry::create([
            'name' => 'Acme Neuro', 'slug' => 'acme-neuro-'.$owner->id, 'created_by' => $owner->id,
            'status' => 'active', 'authorization_confirmed' => true,
        ]);
    }

    /** @return array<int, bool> post author id => badge */
    private function feedBadges(): array
    {
        return collect($this->actingAs($this->viewer, 'api')->getJson('/api/newsfeed?per_page=20')->assertOk()->json('data'))
            ->reject(fn (array $item): bool => (bool) ($item['is_sponsored'] ?? false))
            ->mapWithKeys(fn (array $item): array => [$item['user']['id'] => $item['user']['has_verified_badge']])
            ->all();
    }

    public function test_only_members_on_an_active_plan_show_the_badge_in_the_feed(): void
    {
        $premium = $this->person();
        $this->subscribe($premium);
        $free = $this->person();
        $lapsed = $this->person();
        $this->subscribe($lapsed, 'canceled', '-1 day');
        $owner = $this->person();
        $this->industryOf($owner);
        $payingOwner = $this->person();
        $this->industryOf($payingOwner);
        $this->subscribe($payingOwner);

        foreach ([$premium, $free, $lapsed, $owner, $payingOwner] as $author) {
            Post::create(['user_id' => $author->id, 'description' => 'Hello', 'visibility' => 'public']);
        }

        $badges = $this->feedBadges();

        $this->assertTrue($badges[$premium->id]);
        $this->assertFalse($badges[$free->id]);
        $this->assertFalse($badges[$lapsed->id]);
        $this->assertFalse($badges[$owner->id], 'Owning an industry page does not earn the badge without a plan.');
        $this->assertTrue($badges[$payingOwner->id]);
    }

    public function test_an_industry_post_carries_the_badge_only_while_the_owner_is_on_a_plan(): void
    {
        $owner = $this->person();
        $industry = $this->industryOf($owner);
        $post = Post::create(['user_id' => $owner->id, 'description' => 'Company news', 'visibility' => 'public']);
        PostIndustry::create(['post_id' => $post->id, 'industry_id' => $industry->id]);

        $industryBadge = fn (): bool => collect($this->actingAs($this->viewer, 'api')->getJson('/api/newsfeed?per_page=20')->assertOk()->json('data'))
            ->firstWhere('id', $post->id)['industry']['has_verified_badge'];

        $this->assertFalse($industryBadge());

        $subscription = $this->subscribe($owner);
        $this->assertTrue($industryBadge());

        $subscription->update(['status' => 'canceled', 'ends_at' => now()->subMinute()]);
        $this->assertFalse($industryBadge());
    }

    public function test_the_badge_reaches_likes_and_comments(): void
    {
        $premium = $this->person();
        $this->subscribe($premium);
        $free = $this->person();
        $post = Post::create(['user_id' => $free->id, 'description' => 'Hello', 'visibility' => 'public']);
        PostLike::create(['post_id' => $post->id, 'user_id' => $premium->id]);
        PostLike::create(['post_id' => $post->id, 'user_id' => $free->id]);
        Comment::create(['post_id' => $post->id, 'user_id' => $premium->id, 'comment' => 'Nice']);

        $likes = collect($this->actingAs($this->viewer, 'api')->getJson("/api/liked-list/{$post->id}")->assertOk()->json('data'))
            ->mapWithKeys(fn (array $like): array => [$like['id'] => $like['has_verified_badge']]);
        $this->assertTrue($likes[$premium->id]);
        $this->assertFalse($likes[$free->id]);

        $comments = $this->actingAs($this->viewer, 'api')->getJson("/api/comment-list/{$post->id}")->assertOk()->json('data');
        $this->assertTrue($comments[0]['user']['has_verified_badge']);
    }

    public function test_a_new_plan_shows_the_badge_straight_away(): void
    {
        $member = $this->person();
        Post::create(['user_id' => $member->id, 'description' => 'Hello', 'visibility' => 'public']);

        $this->assertFalse($this->feedBadges()[$member->id]);

        $this->subscribe($member);

        $this->assertTrue($this->feedBadges()[$member->id]);
    }

    public function test_a_feed_page_answers_every_badge_with_a_fixed_number_of_queries(): void
    {
        $authors = collect(range(1, 6))->map(fn (): User => $this->person());
        $authors->each(fn (User $author) => $this->subscribe($author));
        $authors->each(fn (User $author) => Post::create(['user_id' => $author->id, 'description' => 'Hi', 'visibility' => 'public']));

        $this->actingAs($this->viewer, 'api');
        DB::enableQueryLog();
        $this->getJson('/api/newsfeed?per_page=20')->assertOk();
        $badgeQueries = collect(DB::getQueryLog())
            ->filter(fn (array $q): bool => str_contains($q['query'], 'from `subscriptions`') && str_contains($q['query'], '`user_id` in'))
            ->count();
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(2, $badgeQueries);
    }
}
