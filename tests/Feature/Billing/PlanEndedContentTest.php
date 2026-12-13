<?php

namespace Tests\Feature\Billing;

use App\Enums\IndustryJobPostStatus;
use App\Enums\PlanType;
use App\Models\Industry;
use App\Models\IndustryCategory;
use App\Models\IndustryJobPost;
use App\Models\IndustryProduct;
use App\Models\IndustrySections;
use App\Models\Plan;
use App\Models\Publication;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Content made under a plan stays live for everyone after the plan ends (client decision,
 * Dec 2026). The owner can still see it and pause, close or delete it, but posting, editing and
 * putting something live again need the plan.
 */
class PlanEndedContentTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $viewer;

    private Industry $industry;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);

        $this->owner = $this->member();
        $this->viewer = $this->member();
        $this->industry = Industry::create([
            'created_by' => $this->owner->id, 'name' => 'Lapsed Co', 'slug' => 'lapsed-co',
            'industry' => 'biotechnology', 'status' => 'active', 'logo' => 'https://cdn.example.com/logo.png',
        ]);

        // The Industry Pro plan the owner had, now over.
        $plan = Plan::create([
            'name' => 'Industry Pro Monthly', 'plan_type' => PlanType::INDUSTRY->value, 'billing_rate' => 19.99,
            'billing_cycle' => 'monthly', 'features' => ['product_advertisement'], 'status' => 'active',
        ]);
        Subscription::create([
            'user_id' => $this->owner->id, 'plan_id' => $plan->id, 'platform' => 'stripe', 'status' => 'canceled',
            'current_period_start' => now()->subMonths(2), 'current_period_end' => now()->subMonth(), 'ends_at' => now()->subMonth(),
        ]);
    }

    public function test_products_stay_in_the_public_feed_after_the_plan_ends(): void
    {
        $product = $this->product();

        $ids = collect($this->actingAs($this->viewer, 'api')
            ->getJson('/api/industry/product-feed?network_type=psychology&industry_type=biotechnology&flat=1')
            ->assertOk()
            ->json('data'))->pluck('id');

        $this->assertTrue($ids->contains($product->id));
        $this->actingAs($this->viewer, 'api')->getJson("/api/industry/products/{$product->id}/details")->assertOk();
    }

    public function test_jobs_stay_in_the_public_feed_after_the_plan_ends(): void
    {
        $job = $this->job();

        $ids = collect($this->actingAs($this->viewer, 'api')->getJson('/api/industry/jobsfeed')->assertOk()->json('data'))->pluck('id');

        $this->assertTrue($ids->contains($job->id));
    }

    public function test_publications_stay_in_the_public_feed_after_the_plan_ends(): void
    {
        $publication = Publication::factory()->peerReviewed($this->owner)->create(['network_type' => 'psychology']);

        $ids = collect($this->actingAs($this->viewer, 'api')
            ->getJson('/api/publications/feed?network_type=psychology&per_page=100')
            ->assertOk()
            ->json('data'))->pluck('id');

        $this->assertTrue($ids->contains($publication->id));
    }

    public function test_the_owner_still_sees_their_product_dashboard_and_listings(): void
    {
        $product = $this->product();

        $this->actingAs($this->owner, 'api')->getJson('/api/industry/products/dashboard')
            ->assertOk()
            ->assertJsonPath('data.total_products', 1);

        $ids = collect($this->actingAs($this->owner, 'api')->getJson('/api/industry/products/my-listings')->assertOk()->json('data'))->pluck('id');
        $this->assertTrue($ids->contains($product->id));
    }

    public function test_the_owner_can_pause_and_delete_a_product_but_not_edit_or_relaunch_it(): void
    {
        $product = $this->product();

        $this->actingAs($this->owner, 'api')
            ->postJson("/api/industry/products/{$product->id}/update", ['product_name' => 'Renamed', 'status' => 'active'])
            ->assertForbidden()
            ->assertJsonPath('code', 'plan_required');
        $this->assertSame('Lab Device', $product->fresh()->product_name);

        $this->actingAs($this->owner, 'api')
            ->patchJson("/api/industry/products/{$product->id}/status", ['status' => 'inactive'])
            ->assertOk();

        $this->actingAs($this->owner, 'api')
            ->patchJson("/api/industry/products/{$product->id}/status", ['status' => 'active'])
            ->assertForbidden();
        $this->assertSame('inactive', $product->fresh()->status);

        $this->actingAs($this->owner, 'api')->deleteJson("/api/industry/products/{$product->id}/delete")->assertOk();
    }

    public function test_the_owner_can_close_a_job_and_see_applicants_but_not_republish_it(): void
    {
        $job = $this->job();

        $this->actingAs($this->owner, 'api')->getJson('/api/industry/my-job-posts')->assertOk();
        $this->actingAs($this->owner, 'api')->getJson("/api/industry/job-post/{$job->id}/applicants")->assertOk();

        $this->actingAs($this->owner, 'api')
            ->patchJson("/api/industry/job-post/{$job->id}/status", ['status' => 'closed'])
            ->assertOk();

        $this->actingAs($this->owner, 'api')
            ->patchJson("/api/industry/job-post/{$job->id}/status", ['status' => 'published'])
            ->assertForbidden();
    }

    public function test_a_lapsed_owner_cannot_boost_a_product_or_a_publication(): void
    {
        $product = $this->product();
        $publication = Publication::factory()->peerReviewed($this->owner)->create(['network_type' => 'psychology']);

        foreach (['order-summary' => 'getJson', 'send-otp' => 'postJson', 'purchase' => 'postJson'] as $step => $method) {
            $this->actingAs($this->owner, 'api')->{$method}("/api/industry/products/{$product->id}/boost/{$step}", ['otp' => '1234', 'payment_method' => 'pm_x'])
                ->assertForbidden()->assertJsonPath('code', 'plan_required');
            $this->actingAs($this->owner, 'api')->{$method}("/api/publications/{$publication->id}/boost/{$step}", ['otp' => '1234', 'payment_method' => 'pm_x'])
                ->assertForbidden()->assertJsonPath('code', 'plan_required');
        }
    }

    public function test_a_premium_member_can_still_boost_their_publication(): void
    {
        $premium = Plan::create([
            'name' => 'Premium Monthly', 'plan_type' => PlanType::PREMIUM->value, 'billing_rate' => 4.99,
            'billing_cycle' => 'monthly', 'features' => ['job_applications'], 'status' => 'active',
        ]);
        Subscription::create([
            'user_id' => $this->viewer->id, 'plan_id' => $premium->id, 'platform' => 'stripe', 'status' => 'active',
            'current_period_start' => now()->subDay(), 'current_period_end' => now()->addMonth(),
        ]);
        $publication = Publication::factory()->peerReviewed($this->viewer)->create(['network_type' => 'psychology']);

        $this->actingAs($this->viewer, 'api')->getJson("/api/publications/{$publication->id}/boost/order-summary")
            ->assertJsonMissingPath('code');
    }

    private function member(): User
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        UserProfile::create(['user_id' => $user->id]);

        return $user;
    }

    private function product(): IndustryProduct
    {
        $section = IndustrySections::firstOrCreate(['name' => 'Lab Devices', 'network_type' => 'psychology', 'industry_type' => 'biotechnology']);
        $category = IndustryCategory::firstOrCreate(['section_id' => $section->id, 'category_name' => 'EEGs']);

        return IndustryProduct::create([
            'section_id' => $section->id, 'category_id' => $category->id, 'creator_id' => $this->owner->id,
            'industry_id' => $this->industry->id, 'network_type' => 'psychology', 'industry_type' => 'biotechnology',
            'product_name' => 'Lab Device', 'slug' => 'lab-device', 'description' => 'Description.', 'status' => 'active',
        ]);
    }

    private function job(): IndustryJobPost
    {
        return IndustryJobPost::create([
            'job_id' => 'LAP01', 'industry_id' => $this->industry->id, 'created_by' => $this->owner->id,
            'job_title' => 'Engineer', 'slug' => 'engineer-lap01', 'job_description' => 'We are hiring.',
            'work_mode' => 'remote', 'employment_type' => 'full-time', 'email' => 'careers@example.com',
            'phone_number' => '+15550100', 'salary_min' => 50000, 'salary_max' => 80000, 'salary_type' => 'monthly',
            'status' => IndustryJobPostStatus::PUBLISHED,
            'announcement_start_date' => now()->subDay(), 'announcement_end_date' => now()->addDays(10),
        ]);
    }
}
