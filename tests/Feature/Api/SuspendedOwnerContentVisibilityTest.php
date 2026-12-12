<?php

namespace Tests\Feature\Api;

use App\Enums\IndustryJobPostStatus;
use App\Models\Industry;
use App\Models\IndustryCategory;
use App\Models\IndustryJobPost;
use App\Models\IndustryProduct;
use App\Models\IndustrySections;
use App\Models\Publication;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SuspendedOwnerContentVisibilityTest extends TestCase
{
    use RefreshDatabase;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);

        $this->viewer = $this->makeMember();
    }

    public function test_suspended_owners_company_page_is_hidden_from_other_members(): void
    {
        $owner = $this->makeMember();
        $industry = $this->makeIndustry($owner, 'hidden-co');

        $this->actingAs($this->viewer, 'api')
            ->getJson("/api/industry/show/{$industry->slug}")
            ->assertOk();

        $owner->update(['is_suspended' => true]);

        $this->actingAs($this->viewer, 'api')
            ->getJson("/api/industry/show/{$industry->slug}")
            ->assertNotFound();

        $this->actingAs($this->viewer, 'api')
            ->getJson("/api/industry/{$industry->slug}/jobs")
            ->assertNotFound();
    }

    public function test_page_owned_by_admin_account_stays_visible(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $industry = $this->makeIndustry($admin, 'platform-page');

        $this->actingAs($this->viewer, 'api')
            ->getJson("/api/industry/show/{$industry->slug}")
            ->assertOk();

        $this->assertTrue(Industry::query()->visibleToMembers()->whereKey($industry->id)->exists());
    }

    public function test_suspended_owners_products_are_missing_from_product_feed(): void
    {
        $visibleOwner = $this->makeMember();
        $hiddenOwner = $this->makeMember();
        $visibleProduct = $this->makeProduct($visibleOwner, $this->makeIndustry($visibleOwner, 'visible-co'), 'Visible Device');
        $hiddenProduct = $this->makeProduct($hiddenOwner, $this->makeIndustry($hiddenOwner, 'hidden-co'), 'Hidden Device');

        $hiddenOwner->update(['is_suspended' => true]);

        $ids = collect($this->actingAs($this->viewer, 'api')
            ->getJson('/api/industry/product-feed?network_type=psychology&industry_type=biotechnology&flat=1')
            ->assertOk()
            ->json('data'))->pluck('id');

        $this->assertTrue($ids->contains($visibleProduct->id));
        $this->assertFalse($ids->contains($hiddenProduct->id));

        // Section-grouped overview (raw ranked query) must hide it too.
        $overview = $this->actingAs($this->viewer, 'api')
            ->getJson('/api/industry/product-feed?network_type=psychology&industry_type=biotechnology')
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Visible Device', $overview);
        $this->assertStringNotContainsString('Hidden Device', $overview);

        $this->actingAs($this->viewer, 'api')
            ->getJson("/api/industry/products/{$hiddenProduct->id}/details")
            ->assertNotFound();
    }

    public function test_suspended_owners_jobs_are_missing_from_jobs_feed(): void
    {
        $visibleOwner = $this->makeMember();
        $hiddenOwner = $this->makeMember();
        $visibleJob = $this->makeJob($visibleOwner, $this->makeIndustry($visibleOwner, 'visible-co'), 'VIS01');
        $hiddenJob = $this->makeJob($hiddenOwner, $this->makeIndustry($hiddenOwner, 'hidden-co'), 'HID01');

        $hiddenOwner->update(['is_suspended' => true]);

        $ids = collect($this->actingAs($this->viewer, 'api')
            ->getJson('/api/industry/jobsfeed')
            ->assertOk()
            ->json('data'))->pluck('id');

        $this->assertTrue($ids->contains($visibleJob->id));
        $this->assertFalse($ids->contains($hiddenJob->id));

        $this->actingAs($this->viewer, 'api')
            ->getJson("/api/industry/job-post/{$hiddenJob->slug}")
            ->assertNotFound();
    }

    public function test_suspended_members_personal_publication_is_hidden(): void
    {
        $visibleAuthor = $this->makeMember();
        $hiddenAuthor = $this->makeMember();
        $visible = Publication::factory()->peerReviewed($visibleAuthor)->create(['network_type' => 'psychology']);
        $hidden = Publication::factory()->peerReviewed($hiddenAuthor)->create(['network_type' => 'psychology']);

        $hiddenAuthor->update(['is_suspended' => true]);

        $ids = $this->publicationFeedIds();
        $this->assertTrue($ids->contains($visible->id));
        $this->assertFalse($ids->contains($hidden->id));

        $this->actingAs($this->viewer, 'api')
            ->getJson("/api/publications/{$hidden->id}/details")
            ->assertNotFound();
    }

    public function test_closed_members_publication_is_hidden(): void
    {
        $author = $this->makeMember();
        $publication = Publication::factory()->peerReviewed($author)->create(['network_type' => 'psychology']);

        $author->delete();

        $this->assertFalse($this->publicationFeedIds()->contains($publication->id));

        $this->actingAs($this->viewer, 'api')
            ->getJson("/api/publications/{$publication->id}/details")
            ->assertNotFound();
    }

    private function publicationFeedIds()
    {
        return collect($this->actingAs($this->viewer, 'api')
            ->getJson('/api/publications/feed?network_type=psychology&per_page=100')
            ->assertOk()
            ->json('data'))->pluck('id');
    }

    private function makeMember(): User
    {
        $user = User::factory()->create();
        $user->assignRole('user');
        UserProfile::create(['user_id' => $user->id]);

        return $user;
    }

    private function makeIndustry(User $owner, string $slug): Industry
    {
        return Industry::create([
            'created_by' => $owner->id,
            'name' => ucfirst($slug),
            'slug' => $slug,
            'industry' => 'biotechnology',
            'status' => 'active',
            'logo' => 'https://cdn.example.com/logo.png',
        ]);
    }

    private function makeProduct(User $owner, Industry $industry, string $name): IndustryProduct
    {
        $section = IndustrySections::firstOrCreate([
            'name' => 'Lab Devices',
            'network_type' => 'psychology',
            'industry_type' => 'biotechnology',
        ]);
        $category = IndustryCategory::firstOrCreate([
            'section_id' => $section->id,
            'category_name' => 'EEGs',
        ]);

        return IndustryProduct::create([
            'section_id' => $section->id,
            'category_id' => $category->id,
            'creator_id' => $owner->id,
            'industry_id' => $industry->id,
            'network_type' => 'psychology',
            'industry_type' => 'biotechnology',
            'product_name' => $name,
            'slug' => str($name)->slug()->toString(),
            'description' => 'Description.',
            'status' => 'active',
        ]);
    }

    private function makeJob(User $owner, Industry $industry, string $jobId): IndustryJobPost
    {
        return IndustryJobPost::create([
            'job_id' => $jobId,
            'industry_id' => $industry->id,
            'created_by' => $owner->id,
            'job_title' => "Engineer {$jobId}",
            'slug' => strtolower("engineer-{$jobId}"),
            'job_description' => 'We are hiring.',
            'work_mode' => 'remote',
            'employment_type' => 'full-time',
            'email' => 'careers@example.com',
            'phone_number' => '+880123456789',
            'salary_min' => 50000,
            'salary_max' => 80000,
            'salary_type' => 'monthly',
            'status' => IndustryJobPostStatus::PUBLISHED,
            'announcement_start_date' => now()->subDay(),
            'announcement_end_date' => now()->addDays(10),
        ]);
    }
}
