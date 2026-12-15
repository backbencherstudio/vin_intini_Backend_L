<?php

namespace Tests\Feature\Api;

use App\Enums\PlanType;
use App\Models\Education;
use App\Models\Industry;
use App\Models\Institution;
use App\Models\Plan;
use App\Models\Publication;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PublicationTest extends TestCase
{
    use RefreshDatabase;

    private User $industryUser;

    private Industry $industry;

    private User $premiumUser;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // Roles
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);

        // Pro Industry User & Company
        $institution = Institution::firstOrCreate(
            ['name' => 'Test University'],
            ['type' => 'University', 'country' => 'Bangladesh', 'is_verified' => true],
        );

        $this->industryUser = User::factory()->create(['profile_image' => 'profile_photos/test.jpg']);
        $this->industryUser->assignRole('user');
        UserProfile::create([
            'user_id' => $this->industryUser->id,
            'interests' => ['Neuroscience'],
            'about' => 'Industry bio',
            'setup_education_completed' => true,
            'setup_alerts_completed' => true,
        ]);
        Education::create([
            'user_id' => $this->industryUser->id,
            'institution_id' => $institution->id,
            'degree' => 'PhD',
            'field_study' => 'Neuroscience',
            'start_month' => 'January',
            'start_year' => '2018',
            'is_current' => true,
        ]);

        $this->industry = Industry::create([
            'created_by' => $this->industryUser->id,
            'name' => 'MindTech Journal Group',
            'slug' => 'mindtech-journal-group',
            'industry' => 'biotechnology',
            'status' => 'approved',
        ]);

        $industryPlan = Plan::create([
            'name' => 'Pro Industry Plan',
            'plan_type' => PlanType::INDUSTRY->value,
            'billing_rate' => 99.00,
            'billing_cycle' => 'monthly',
            'features' => ['publications'],
            'status' => 'active',
        ]);

        Subscription::create([
            'user_id' => $this->industryUser->id,
            'plan_id' => $industryPlan->id,
            'status' => 'active',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addMonth(),
        ]);

        // Premium User (Individual Scholar / Freelance Researcher)
        $this->premiumUser = User::factory()->create(['profile_image' => 'profile_photos/test.jpg']);
        $this->premiumUser->assignRole('user');
        UserProfile::create([
            'user_id' => $this->premiumUser->id,
            'interests' => ['Psychology'],
            'about' => 'Scholar bio',
            'setup_education_completed' => true,
            'setup_alerts_completed' => true,
        ]);
        Education::create([
            'user_id' => $this->premiumUser->id,
            'institution_id' => $institution->id,
            'degree' => 'PhD',
            'field_study' => 'Psychology',
            'start_month' => 'January',
            'start_year' => '2018',
            'is_current' => true,
        ]);

        $premiumPlan = Plan::create([
            'name' => 'Premium Pro User Plan',
            'plan_type' => PlanType::PREMIUM->value,
            'billing_rate' => 29.99,
            'billing_cycle' => 'monthly',
            'features' => ['publications'],
            'status' => 'active',
        ]);

        Subscription::create([
            'user_id' => $this->premiumUser->id,
            'plan_id' => $premiumPlan->id,
            'status' => 'active',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addMonth(),
        ]);
    }

    public function test_user_without_subscription_cannot_create_publication(): void
    {
        $institution = Institution::firstOrCreate(
            ['name' => 'Test University'],
            ['type' => 'University', 'country' => 'Bangladesh', 'is_verified' => true],
        );
        $unsubscribedUser = User::factory()->create(['profile_image' => 'profile_photos/test.jpg']);
        $unsubscribedUser->assignRole('user');
        UserProfile::create([
            'user_id' => $unsubscribedUser->id,
            'interests' => ['Neuroscience'],
            'about' => 'User bio',
            'setup_education_completed' => true,
            'setup_alerts_completed' => true,
        ]);
        Education::create([
            'user_id' => $unsubscribedUser->id,
            'institution_id' => $institution->id,
            'degree' => 'MD',
            'field_study' => 'Neuroscience',
            'start_month' => 'January',
            'start_year' => '2020',
            'is_current' => true,
        ]);

        $response = $this->actingAs($unsubscribedUser, 'api')->postJson('/api/publications/create', [
            'network_type' => 'neuroscience',
            'publication_type' => 'university',
            'title' => 'Neuroplasticity in Cognitive Rehabilitation',
            'abstract' => 'Comprehensive abstract detailing recent clinical findings.',
            'website_url' => 'https://example.com/study',
            'information_confirmed' => true,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['subscription']);
    }

    public function test_pro_industry_user_creates_professional_publication_under_company(): void
    {
        $pdf = UploadedFile::fake()->create('research_overview.pdf', 500, 'application/pdf');

        $response = $this->actingAs($this->industryUser, 'api')->postJson('/api/publications/create', [
            'network_type' => 'neuroscience',
            'publication_type' => 'professional',
            'title' => 'Breakthroughs in Deep Brain Stimulation',
            'abstract' => 'A journal headline overview of next-generation neurological stimulation devices.',
            'authors' => ['Dr. Sarah Connor', 'Dr. Miles Dyson'],
            'website_url' => 'https://mindtech.org/articles/dbs-breakthrough',
            'attachment' => $pdf,
            'information_confirmed' => true,
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('data.title', 'Breakthroughs in Deep Brain Stimulation');
        $response->assertJsonPath('data.publication_type', 'professional');
        $response->assertJsonPath('data.industry_id', $this->industry->id);
        $response->assertJsonPath('data.creator_id', $this->industryUser->id);

        $this->assertDatabaseHas('publications', [
            'title' => 'Breakthroughs in Deep Brain Stimulation',
            'publication_type' => 'professional',
            'industry_id' => $this->industry->id,
            'creator_id' => $this->industryUser->id,
        ]);
    }

    public function test_pro_industry_user_publication_type_is_automatically_set_to_professional_when_omitted(): void
    {
        // Notice publication_type is omitted from request payload
        $response = $this->actingAs($this->industryUser, 'api')->postJson('/api/publications/create', [
            'network_type' => 'neuroscience',
            'title' => 'Automated Type Industry Paper',
            'abstract' => 'This paper was submitted without explicit publication_type field.',
            'website_url' => 'https://mindtech.org/articles/auto-type',
            'information_confirmed' => true,
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('data.title', 'Automated Type Industry Paper');
        $response->assertJsonPath('data.publication_type', 'professional');
        $response->assertJsonPath('data.industry_id', $this->industry->id);

        $this->assertDatabaseHas('publications', [
            'title' => 'Automated Type Industry Paper',
            'publication_type' => 'professional',
            'industry_id' => $this->industry->id,
        ]);
    }

    public function test_premium_user_must_provide_publication_type(): void
    {
        // Premium user omits publication_type
        $response = $this->actingAs($this->premiumUser, 'api')->postJson('/api/publications/create', [
            'network_type' => 'psychology',
            'title' => 'Missing Publication Type Study',
            'abstract' => 'Abstract for missing publication type test.',
            'website_url' => 'https://doi.org/10.1000/182',
            'information_confirmed' => true,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['publication_type']);
    }

    public function test_premium_user_can_create_university_or_freelance_publication(): void
    {
        $response = $this->actingAs($this->premiumUser, 'api')->postJson('/api/publications/create', [
            'network_type' => 'psychology',
            'publication_type' => 'university',
            'title' => 'Cognitive Behavioral Therapy for Anxiety Disorders',
            'abstract' => 'Academic research paper covering methodology and patient outcomes over 36 months.',
            'authors' => ['Dr. Evelyn Reed, PhD'],
            'website_url' => 'https://doi.org/10.1000/182',
            'information_confirmed' => true,
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('data.title', 'Cognitive Behavioral Therapy for Anxiety Disorders');
        $response->assertJsonPath('data.publication_type', 'university');
        $response->assertJsonPath('data.industry_id', null);
        $response->assertJsonPath('data.creator_id', $this->premiumUser->id);

        $this->assertDatabaseHas('publications', [
            'title' => 'Cognitive Behavioral Therapy for Anxiety Disorders',
            'publication_type' => 'university',
            'industry_id' => null,
            'creator_id' => $this->premiumUser->id,
        ]);
    }

    public function test_premium_user_cannot_select_professional_publication_category(): void
    {
        $response = $this->actingAs($this->premiumUser, 'api')->postJson('/api/publications/create', [
            'network_type' => 'psychology',
            'publication_type' => 'professional',
            'title' => 'Unauthorized Industry Article',
            'abstract' => 'Trying to submit under professional category without Pro Industry subscription.',
            'website_url' => 'https://example.com',
            'information_confirmed' => true,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['publication_type']);
    }

    /**
     * Closing an account keeps the member's publications so they can come back
     * with them (or the platform can take them over at purge), but nobody else
     * sees them while the account is closed.
     */
    public function test_closing_premium_account_keeps_personal_publications_hidden(): void
    {
        $publication = Publication::create([
            'creator_id' => $this->premiumUser->id,
            'industry_id' => null,
            'network_type' => 'psychology',
            'publication_type' => 'freelance',
            'title' => 'Independent Clinical Study',
            'slug' => 'independent-clinical-study',
            'abstract' => 'Abstract for clinical study.',
            'website_url' => 'https://example.com/study',
            'information_confirmed' => true,
            'status' => 'active',
        ]);

        $this->assertDatabaseHas('publications', ['id' => $publication->id, 'deleted_at' => null]);

        $this->premiumUser->delete();

        $this->assertDatabaseHas('publications', ['id' => $publication->id, 'deleted_at' => null]);
        $this->assertFalse(Publication::query()->visibleToMembers()->whereKey($publication->id)->exists());
    }

    public function test_industry_member_lists_a_personal_publication_handed_to_them(): void
    {
        $handedOver = Publication::create([
            'creator_id' => $this->industryUser->id,
            'industry_id' => null,
            'network_type' => 'psychology',
            'publication_type' => 'freelance',
            'title' => 'Handed Over Study',
            'slug' => 'handed-over-study',
            'abstract' => 'Abstract.',
            'website_url' => 'https://example.com/handed',
            'information_confirmed' => true,
            'status' => 'active',
        ]);

        $this->actingAs($this->industryUser, 'api')
            ->getJson('/api/publications/my-listings?per_page=100')
            ->assertOk()
            ->assertJsonFragment(['id' => $handedOver->id]);
    }

    public function test_deleting_pro_industry_user_preserves_company_publication(): void
    {
        $publication = Publication::create([
            'creator_id' => $this->industryUser->id,
            'industry_id' => $this->industry->id,
            'network_type' => 'neuroscience',
            'publication_type' => 'professional',
            'title' => 'Corporate Neuro Journal Issue 12',
            'slug' => 'corporate-neuro-journal-issue-12',
            'abstract' => 'Company publication overview.',
            'website_url' => 'https://example.com/issue-12',
            'information_confirmed' => true,
            'status' => 'active',
        ]);

        // Delete user
        $this->industryUser->delete();

        // Publication must remain alive under the industry
        $this->assertDatabaseHas('publications', [
            'id' => $publication->id,
            'industry_id' => $this->industry->id,
            'deleted_at' => null,
        ]);
    }

    public function test_public_feed_filters_by_network_and_tabs(): void
    {
        // 1 Professional publication in Neuroscience
        Publication::create([
            'creator_id' => $this->industryUser->id,
            'industry_id' => $this->industry->id,
            'network_type' => 'neuroscience',
            'publication_type' => 'professional',
            'title' => 'Professional Neuro Journal',
            'slug' => 'professional-neuro-journal',
            'abstract' => 'Neuro journal abstract.',
            'website_url' => 'https://example.com/neuro',
            'status' => 'active',
        ]);

        // 1 University paper in Neuroscience
        Publication::create([
            'creator_id' => $this->premiumUser->id,
            'industry_id' => null,
            'network_type' => 'neuroscience',
            'publication_type' => 'university',
            'title' => 'Academic Synaptic Plasticity Paper',
            'slug' => 'academic-synaptic-plasticity-paper',
            'abstract' => 'University lab abstract.',
            'website_url' => 'https://example.com/plasticity',
            'status' => 'active',
        ]);

        // Test Professional tab (publication_type=professional)
        $responseProf = $this->actingAs($this->industryUser, 'api')
            ->getJson('/api/publications/feed?network_type=neuroscience&publication_type=professional');
        $responseProf->assertStatus(200);
        $responseProf->assertJsonCount(1, 'data');
        $responseProf->assertJsonPath('data.0.publication_type', 'professional');
        $responseProf->assertJsonPath('data.0.industry.name', $this->industry->name);
        $responseProf->assertJsonPath('data.0.user', null);
        $responseProf->assertJsonStructure([
            'success',
            'message',
            'data',
            'pagination' => [
                'per_page',
                'next_cursor',
                'prev_cursor',
                'has_more_pages',
            ],
        ]);

        // Test University tab (publication_type=university)
        $responseUni = $this->actingAs($this->industryUser, 'api')
            ->getJson('/api/publications/feed?network_type=neuroscience&publication_type=university');
        $responseUni->assertStatus(200);
        $responseUni->assertJsonCount(1, 'data');
        $responseUni->assertJsonPath('data.0.publication_type', 'university');
        $expectedUserName = trim($this->premiumUser->first_name.' '.$this->premiumUser->last_name);
        $responseUni->assertJsonPath('data.0.user.name', $expectedUserName ?: $this->premiumUser->username);
        $responseUni->assertJsonPath('data.0.industry', null);
    }

    public function test_public_feed_cursor_pagination_orders_latest_on_top(): void
    {
        $pub1 = Publication::create([
            'creator_id' => $this->premiumUser->id,
            'network_type' => 'psychology',
            'publication_type' => 'university',
            'title' => 'First Created Publication',
            'slug' => 'first-created-publication',
            'abstract' => 'First abstract.',
            'website_url' => 'https://example.com/pub1',
            'status' => 'active',
        ]);

        $pub2 = Publication::create([
            'creator_id' => $this->premiumUser->id,
            'network_type' => 'psychology',
            'publication_type' => 'university',
            'title' => 'Second Created Publication',
            'slug' => 'second-created-publication',
            'abstract' => 'Second abstract.',
            'website_url' => 'https://example.com/pub2',
            'status' => 'active',
        ]);

        $pub3 = Publication::create([
            'creator_id' => $this->premiumUser->id,
            'network_type' => 'psychology',
            'publication_type' => 'university',
            'title' => 'Third (Latest) Publication',
            'slug' => 'third-latest-publication',
            'abstract' => 'Third abstract.',
            'website_url' => 'https://example.com/pub3',
            'status' => 'active',
        ]);

        // Request page 1 with per_page=2
        $page1 = $this->actingAs($this->premiumUser, 'api')
            ->getJson('/api/publications/feed?network_type=psychology&publication_type=university&per_page=2');
        $page1->assertStatus(200);
        $page1->assertJsonCount(2, 'data');

        // Check latest is first
        $page1->assertJsonPath('data.0.id', $pub3->id);
        $page1->assertJsonPath('data.1.id', $pub2->id);
        $page1->assertJsonPath('pagination.has_more_pages', true);

        $nextCursor = $page1->json('pagination.next_cursor');
        $this->assertNotNull($nextCursor);

        // Request page 2 using next_cursor
        $page2 = $this->actingAs($this->premiumUser, 'api')
            ->getJson('/api/publications/feed?network_type=psychology&publication_type=university&per_page=2&cursor='.$nextCursor);
        $page2->assertStatus(200);
        $page2->assertJsonCount(1, 'data');
        $page2->assertJsonPath('data.0.id', $pub1->id);
        $page2->assertJsonPath('pagination.has_more_pages', false);
    }

    public function test_show_publication_records_unique_view_and_increments_views_count(): void
    {
        $publication = Publication::create([
            'creator_id' => $this->premiumUser->id,
            'industry_id' => null,
            'network_type' => 'psychology',
            'publication_type' => 'university',
            'title' => 'View Counting Test Study',
            'slug' => 'view-counting-test-study',
            'abstract' => 'Checking view tracking.',
            'website_url' => 'https://example.com/study',
            'status' => 'active',
            'views_count' => 0,
        ]);

        // First view by user A -> increments both unique & total views
        $this->actingAs($this->industryUser, 'api')
            ->getJson("/api/publications/{$publication->id}/details")
            ->assertStatus(200)
            ->assertJsonPath('data.views_count', 1)
            ->assertJsonPath('data.unique_views_count', 1);
        $this->assertEquals(1, $publication->fresh()->views_count);
        $this->assertEquals(1, $publication->fresh()->unique_views_count);

        // Same user A repeats within 30s cooldown -> neither should increment
        $this->actingAs($this->industryUser, 'api')
            ->getJson("/api/publications/{$publication->id}/details")
            ->assertStatus(200);
        $this->assertEquals(1, $publication->fresh()->views_count);
        $this->assertEquals(1, $publication->fresh()->unique_views_count);

        // After 30s cooldown expires, user A returns -> total views increments, unique views stays 1
        Cache::forget("publication_view_throttle_{$publication->id}_user_{$this->industryUser->id}");
        $this->actingAs($this->industryUser, 'api')
            ->getJson("/api/publications/{$publication->id}/details")
            ->assertStatus(200)
            ->assertJsonPath('data.views_count', 2)
            ->assertJsonPath('data.unique_views_count', 1);

        // Distinct user B views -> both total (3) and unique (2) increment
        $distinctUser = User::factory()->create();
        $distinctUser->assignRole('user');
        UserProfile::create(['user_id' => $distinctUser->id]);
        $this->actingAs($distinctUser, 'api')
            ->getJson("/api/publications/{$publication->id}/details")
            ->assertStatus(200)
            ->assertJsonPath('data.views_count', 3)
            ->assertJsonPath('data.unique_views_count', 2);
        $this->assertEquals(3, $publication->fresh()->views_count);
        $this->assertEquals(2, $publication->fresh()->unique_views_count);

        // Owner views own publication -> never increments either count
        $this->actingAs($this->premiumUser, 'api')
            ->getJson("/api/publications/{$publication->id}/details")
            ->assertStatus(200);
        $this->assertEquals(3, $publication->fresh()->views_count);
        $this->assertEquals(2, $publication->fresh()->unique_views_count);

        // Inactive publication cannot be viewed by non-owner (404) and does not increment views
        $publication->update(['status' => Publication::STATUS_INACTIVE]);
        $this->actingAs($distinctUser, 'api')
            ->getJson("/api/publications/{$publication->id}/details")
            ->assertStatus(404);
        $this->assertEquals(3, $publication->fresh()->views_count);
    }

    public function test_show_publication_details_returns_file_extensions(): void
    {
        $publication = Publication::create([
            'creator_id' => $this->premiumUser->id,
            'industry_id' => null,
            'network_type' => 'psychology',
            'publication_type' => 'university',
            'title' => 'File Extension Test',
            'slug' => 'file-extension-test',
            'abstract' => 'Checking file extensions.',
            'attachment' => 'publications/attachments/sample-paper.pdf',
            'website_url' => 'https://example.com/study',
            'status' => 'active',
            'views_count' => 0,
        ]);

        $this->actingAs($this->premiumUser, 'api')
            ->getJson("/api/publications/{$publication->id}/details")
            ->assertStatus(200)
            ->assertJsonPath('data.file_extension', 'pdf');
    }

    public function test_toggle_like_updates_likes_count(): void
    {
        $publication = Publication::create([
            'creator_id' => $this->premiumUser->id,
            'industry_id' => null,
            'network_type' => 'psychology',
            'publication_type' => 'freelance',
            'title' => 'Liking System Test',
            'slug' => 'liking-system-test',
            'abstract' => 'Checking liking functionality.',
            'website_url' => 'https://example.com/like',
            'status' => 'active',
            'likes_count' => 0,
        ]);

        // Like
        $likeRes = $this->actingAs($this->industryUser, 'api')->postJson("/api/publications/{$publication->id}/like");
        $likeRes->assertStatus(200);
        $likeRes->assertJsonPath('data.is_liked', true);
        $likeRes->assertJsonPath('data.likes_count', 1);

        // Unlike
        $unlikeRes = $this->actingAs($this->industryUser, 'api')->postJson("/api/publications/{$publication->id}/like");
        $unlikeRes->assertStatus(200);
        $unlikeRes->assertJsonPath('data.is_liked', false);
        $unlikeRes->assertJsonPath('data.likes_count', 0);
    }

    public function test_author_can_update_and_delete_publication(): void
    {
        $publication = Publication::create([
            'creator_id' => $this->premiumUser->id,
            'industry_id' => null,
            'network_type' => 'psychology',
            'publication_type' => 'university',
            'title' => 'Original Study Title',
            'slug' => 'original-study-title',
            'abstract' => 'Original abstract.',
            'website_url' => 'https://example.com/orig',
            'status' => 'active',
        ]);

        // Update
        $updateRes = $this->actingAs($this->premiumUser, 'api')->putJson("/api/publications/{$publication->id}/update", [
            'title' => 'Updated Study Title',
            'abstract' => 'Updated abstract content.',
        ]);
        $updateRes->assertStatus(200);
        $updateRes->assertJsonPath('data.title', 'Updated Study Title');

        // Delete
        $deleteRes = $this->actingAs($this->premiumUser, 'api')->deleteJson("/api/publications/{$publication->id}/delete");
        $deleteRes->assertStatus(200);
        $this->assertSoftDeleted('publications', ['id' => $publication->id]);
    }

    public function test_my_listings_returns_cards_and_publications(): void
    {
        Publication::create([
            'creator_id' => $this->industryUser->id,
            'industry_id' => $this->industry->id,
            'network_type' => 'psychology',
            'publication_type' => 'professional',
            'title' => 'Industry Study Title',
            'slug' => 'industry-study-title',
            'abstract' => 'Study abstract.',
            'website_url' => 'https://example.com/study',
            'status' => 'active',
            'views_count' => 150,
            'likes_count' => 12,
        ]);

        $res = $this->actingAs($this->industryUser, 'api')->getJson('/api/publications/my-listings');

        $res->assertStatus(200);
        $res->assertJsonStructure([
            'success',
            'message',
            'cards' => [
                'all_publications' => ['title', 'total', 'growth', 'growth_percentage', 'is_positive'],
                'active_publications' => ['title', 'total', 'growth', 'growth_percentage', 'badge', 'is_positive'],
                'publication_views' => ['title', 'total', 'growth', 'growth_percentage', 'is_positive'],
                'total_likes' => ['title', 'total', 'growth', 'growth_percentage', 'is_positive'],
            ],
            'data',
            'pagination',
        ]);
        $res->assertJsonPath('cards.all_publications.total', 1);
        $res->assertJsonPath('cards.active_publications.total', 1);
        $res->assertJsonPath('cards.publication_views.total', 150);
    }

    public function test_website_url_is_optional_and_new_statuses_work_across_create_update_and_feed(): void
    {
        // 1. Premium user creates publication WITHOUT website_url and with status 'seeking_peer_review'
        $createRes = $this->actingAs($this->premiumUser, 'api')->postJson('/api/publications/create', [
            'network_type' => 'psychology',
            'publication_type' => 'university',
            'title' => 'Student Peer Review Paper',
            'abstract' => 'Seeking peer review without external reference URL.',
            'authors' => ['Student Researcher'],
            'status' => 'seeking_peer_review',
            'information_confirmed' => true,
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.website_url', null)
            ->assertJsonPath('data.status', 'seeking_peer_review')
            ->assertJsonPath('data.status_label', 'Seeking Peer Review');

        $pubId = $createRes->json('data.id');

        // 2. Pro Industry user creates publication with www. reference URL and status 'complete'
        $industryRes = $this->actingAs($this->industryUser, 'api')->postJson('/api/publications/create', [
            'network_type' => 'psychology',
            'title' => 'Completed Industry Monograph',
            'abstract' => 'Completed study.',
            'website_url' => 'www.example.com/study',
            'status' => 'complete',
            'information_confirmed' => true,
        ]);

        $industryRes->assertStatus(201)
            ->assertJsonPath('data.website_url', 'https://www.example.com/study')
            ->assertJsonPath('data.status', 'complete')
            ->assertJsonPath('data.status_label', 'Complete');

        // 3. Public feed includes published, complete, and seeking_peer_review
        $feedRes = $this->actingAs($this->premiumUser, 'api')
            ->getJson('/api/publications/feed?network_type=psychology');
        $feedRes->assertOk();
        $feedIds = collect($feedRes->json('data'))->pluck('id')->all();
        $this->assertContains($pubId, $feedIds);
        $this->assertContains($industryRes->json('data.id'), $feedIds);

        // 4. Update publication status to 'inactive' -> hidden from public feed, still in my-listings
        $this->actingAs($this->premiumUser, 'api')
            ->patchJson("/api/publications/{$pubId}/status", ['status' => 'inactive'])
            ->assertOk()
            ->assertJsonPath('data.status', 'inactive');

        $afterInactiveFeed = $this->actingAs($this->premiumUser, 'api')
            ->getJson('/api/publications/feed?network_type=psychology')
            ->assertOk();
        $this->assertNotContains($pubId, collect($afterInactiveFeed->json('data'))->pluck('id')->all());

        $myListingsRes = $this->actingAs($this->premiumUser, 'api')
            ->getJson('/api/publications/my-listings')
            ->assertOk();
        $this->assertContains($pubId, collect($myListingsRes->json('data'))->pluck('id')->all());

        // 5. Re-publish to 'published' -> visible again on public feed
        $this->actingAs($this->premiumUser, 'api')
            ->patchJson("/api/publications/{$pubId}/status", ['status' => 'published'])
            ->assertOk()
            ->assertJsonPath('data.status', 'published');

        $republishedFeed = $this->actingAs($this->premiumUser, 'api')
            ->getJson('/api/publications/feed?network_type=psychology')
            ->assertOk();
        $this->assertContains($pubId, collect($republishedFeed->json('data'))->pluck('id')->all());

        $this->actingAs($this->industryUser, 'api')
            ->putJson("/api/publications/{$industryRes->json('data.id')}/update", ['website_url' => ''])
            ->assertOk()
            ->assertJsonPath('data.website_url', null);
    }

    public function test_new_publication_categories_and_publication_focus_feed_and_homepage_recommendations(): void
    {
        // 1. Industry Pro creates a publication with one of the 5 new categories + publication_focus
        $indRes = $this->actingAs($this->industryUser, 'api')->postJson('/api/publications/create', [
            'network_type' => 'psychology',
            'publication_type' => 'Academic/Peer-Reviewed Journals',
            'publication_focus' => 'Clinical Psychology',
            'title' => 'Clinical CBT Trial 2026',
            'abstract' => 'Randomized trial on CBT outcomes.',
            'status' => 'published',
            'information_confirmed' => true,
        ]);

        $indRes->assertStatus(201)
            ->assertJsonPath('data.publication_type', 'academic_peer_reviewed_journals')
            ->assertJsonPath('data.publication_type_label', 'Academic/Peer-Reviewed Journal')
            ->assertJsonPath('data.publication_focus', 'Clinical Psychology');

        // 2. Premium user creates Student Research / Paper with Neuroimaging focus
        $premRes = $this->actingAs($this->premiumUser, 'api')->postJson('/api/publications/create', [
            'network_type' => 'neuroscience',
            'publication_type' => 'student_research_papers',
            'publication_focus' => 'Neuroimaging',
            'title' => 'fMRI Connectivity in Adolescents',
            'abstract' => 'Student thesis paper on neuroimaging.',
            'status' => 'seeking_peer_review',
            'information_confirmed' => true,
        ]);

        $premRes->assertStatus(201)
            ->assertJsonPath('data.publication_type', 'student_research_papers')
            ->assertJsonPath('data.publication_type_label', 'Student Research / Paper')
            ->assertJsonPath('data.publication_focus', 'Neuroimaging');

        // 3. Unrelated focus publication
        Publication::create([
            'creator_id' => $this->industryUser->id,
            'industry_id' => $this->industry->id,
            'network_type' => 'psychology',
            'publication_type' => 'case_studies_clinical_publications',
            'publication_focus' => 'Forensic Psychology',
            'title' => 'Forensic Assessment Study',
            'slug' => 'forensic-assessment-study',
            'abstract' => 'Forensic case study.',
            'status' => 'published',
        ]);

        // 4. Feed filters by publication_type & publication_focus
        $feedRes = $this->actingAs($this->premiumUser, 'api')
            ->getJson('/api/publications/feed?network_type=psychology&publication_type=academic_peer_reviewed_journals&publication_focus=Clinical+Psychology')
            ->assertOk();
        $this->assertCount(1, $feedRes->json('data'));
        $this->assertSame($indRes->json('data.id'), $feedRes->json('data.0.id'));

        // 5. Recommended homepage feed matches user's profile interests (Psychology -> update to Clinical Psychology + Neuroimaging)
        $this->premiumUser->profile->update(['interests' => ['Clinical Psychology', 'Neuroimaging']]);

        $recRes = $this->actingAs($this->premiumUser->fresh(), 'api')
            ->getJson('/api/publications/recommended')
            ->assertOk();

        $recIds = collect($recRes->json('data'))->pluck('id')->all();
        $this->assertContains($indRes->json('data.id'), $recIds);
        $this->assertContains($premRes->json('data.id'), $recIds);
        $this->assertCount(2, $recIds);
        $this->assertFalse($recRes->json('is_fallback'));

        // 6. Specific focus chip filter on recommended endpoint
        $chipRes = $this->actingAs($this->premiumUser->fresh(), 'api')
            ->getJson('/api/publications/recommended?focus=Neuroimaging')
            ->assertOk();
        $this->assertCount(1, $chipRes->json('data'));
        $this->assertSame($premRes->json('data.id'), $chipRes->json('data.0.id'));
    }

    public function test_my_listings_filters_by_network_type(): void
    {
        $psychPub = Publication::create([
            'creator_id' => $this->industryUser->id,
            'industry_id' => $this->industry->id,
            'network_type' => 'psychology',
            'publication_type' => 'academic_peer_reviewed_journals',
            'publication_focus' => 'Clinical Psychology',
            'title' => 'Psychology My Listing Study',
            'slug' => 'psychology-my-listing-study',
            'abstract' => 'Psychology abstract',
            'status' => 'published',
        ]);

        $neuroPub = Publication::create([
            'creator_id' => $this->industryUser->id,
            'industry_id' => $this->industry->id,
            'network_type' => 'neuroscience',
            'publication_type' => 'case_studies_clinical_publications',
            'publication_focus' => 'Neuroimaging',
            'title' => 'Neuroscience My Listing Study',
            'slug' => 'neuroscience-my-listing-study',
            'abstract' => 'Neuroscience abstract',
            'status' => 'published',
        ]);

        $psychRes = $this->actingAs($this->industryUser, 'api')
            ->getJson('/api/publications/my-listings?network_type=psychology')
            ->assertOk();
        $psychIds = collect($psychRes->json('data'))->pluck('id')->all();
        $this->assertContains($psychPub->id, $psychIds);
        $this->assertNotContains($neuroPub->id, $psychIds);

        $neuroRes = $this->actingAs($this->industryUser, 'api')
            ->getJson('/api/publications/my-listings?network_type=neuroscience')
            ->assertOk();
        $neuroIds = collect($neuroRes->json('data'))->pluck('id')->all();
        $this->assertContains($neuroPub->id, $neuroIds);
        $this->assertNotContains($psychPub->id, $neuroIds);
    }

    public function test_multiple_publication_focuses_can_be_stored_updated_and_filtered(): void
    {
        $res = $this->actingAs($this->industryUser, 'api')->postJson('/api/publications/create', [
            'network_type' => 'psychology',
            'publication_type' => 'Case Study / Clinical Publication',
            'publication_focus' => ['Clinical Psychology', 'Cognitive Psychology', 'Neuroimaging'],
            'title' => 'Multi-Focus Clinical Study',
            'abstract' => 'Combined study across three focus areas.',
            'status' => 'published',
            'information_confirmed' => true,
        ]);

        $res->assertStatus(201)
            ->assertJsonPath('data.publication_type', 'case_studies_clinical_publications')
            ->assertJsonPath('data.publication_type_label', 'Case Study / Clinical Publication')
            ->assertJsonPath('data.publication_focus', 'Clinical Psychology, Cognitive Psychology, Neuroimaging')
            ->assertJsonPath('data.publication_focuses', ['Clinical Psychology', 'Cognitive Psychology', 'Neuroimaging']);

        $pubId = $res->json('data.id');

        // Feed filter by a single focus inside multi-focus JSON
        $feedRes = $this->actingAs($this->premiumUser, 'api')
            ->getJson('/api/publications/feed?network_type=psychology&publication_focus=Cognitive+Psychology')
            ->assertOk();
        $this->assertContains($pubId, collect($feedRes->json('data'))->pluck('id')->all());

        // Feed filter by multiple comma-separated focuses
        $multiFeedRes = $this->actingAs($this->premiumUser, 'api')
            ->getJson('/api/publications/feed?network_type=psychology&publication_focus='.urlencode('Neuroimaging,Affective Neuroscience'))
            ->assertOk();
        $this->assertContains($pubId, collect($multiFeedRes->json('data'))->pluck('id')->all());

        // Recommended matches when user follows one of the selected focus areas
        $this->premiumUser->profile->update(['interests' => ['Neuroimaging']]);
        $recRes = $this->actingAs($this->premiumUser->fresh(), 'api')
            ->getJson('/api/publications/recommended')
            ->assertOk();
        $this->assertContains($pubId, collect($recRes->json('data'))->pluck('id')->all());

        // Update focus areas via array
        $this->actingAs($this->industryUser, 'api')
            ->putJson("/api/publications/{$pubId}/update", [
                'publication_focus' => ['Behavioral Psychology', 'Health Psychology'],
            ])
            ->assertOk()
            ->assertJsonPath('data.publication_focus', 'Behavioral Psychology, Health Psychology')
            ->assertJsonPath('data.publication_focuses', ['Behavioral Psychology', 'Health Psychology']);
    }
}
