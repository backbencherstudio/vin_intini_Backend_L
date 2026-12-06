<?php

namespace Tests\Feature\Api;

use App\Enums\PlanType;
use App\Models\Industry;
use App\Models\IndustryCategory;
use App\Models\IndustryProduct;
use App\Models\IndustrySections;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class IndustryProductTest extends TestCase
{
    use RefreshDatabase;

    private User $creator;

    private Industry $industry;

    private IndustrySections $section;

    private IndustryCategory $subCategory1;

    private IndustryCategory $subCategory2;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // Roles
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);

        // User & Industry
        $this->creator = User::factory()->create();
        $this->creator->assignRole('user');
        UserProfile::create(['user_id' => $this->creator->id]);

        $this->industry = Industry::create([
            'created_by' => $this->creator->id,
            'name' => 'BioPac Systems',
            'slug' => 'biopac-systems',
            'industry' => 'biotechnology',
            'status' => 'approved',
        ]);

        // Pro Industry Subscription for Creator
        $plan = Plan::create([
            'name' => 'Pro Industry Plan',
            'plan_type' => PlanType::INDUSTRY->value,
            'billing_rate' => 99.00,
            'billing_cycle' => 'monthly',
            'features' => ['advertisements'],
            'status' => 'active',
        ]);

        Subscription::create([
            'user_id' => $this->creator->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'current_period_start' => now()->subDay(),
            'current_period_end' => now()->addMonth(),
        ]);

        // Section & Sub-Categories
        $this->section = IndustrySections::create([
            'name' => 'Neuroscientific and Psychophysiological Equipment',
            'network_type' => 'psychology',
            'industry_type' => 'biotechnology',
        ]);

        $this->subCategory1 = IndustryCategory::create([
            'section_id' => $this->section->id,
            'category_name' => 'Brain Scanners',
        ]);

        $this->subCategory2 = IndustryCategory::create([
            'section_id' => $this->section->id,
            'category_name' => 'Physiological Monitoring Devices',
        ]);
    }

    public function test_user_without_subscription_cannot_create_product(): void
    {
        $nonSubscriber = User::factory()->create();
        $nonSubscriber->assignRole('user');
        UserProfile::create(['user_id' => $nonSubscriber->id]);

        $response = $this->actingAs($nonSubscriber, 'api')
            ->postJson('/api/industry/products/create', [
                'product_name' => 'Test Product',
                'network_type' => 'psychology',
                'industry_type' => 'biotechnology',
                'section_id' => $this->section->id,
                'category_id' => $this->subCategory1->id,
                'description' => 'Test description',
                'product_url' => 'https://example.com/product',
                'image' => UploadedFile::fake()->image('product.jpg'),
                'information_confirmed' => true,
            ]);

        $response->assertStatus(403)
            ->assertJsonPath('success', false);
    }

    public function test_subscribed_user_can_create_product(): void
    {
        $payload = [
            'product_name' => 'BioPac MP160',
            'network_type' => 'psychology',
            'industry_type' => 'biotechnology',
            'section_id' => $this->section->id,
            'category_id' => $this->subCategory1->id,
            'description' => 'High resolution functional brain imaging with real time analysis.',
            'product_url' => 'https://biopac.com/mp160',
            'image' => UploadedFile::fake()->image('mp160.jpg'),
            'tags' => ['Biotechnology', 'Brain Health'],
            'information_confirmed' => true,
        ];

        $response = $this->actingAs($this->creator, 'api')
            ->postJson('/api/industry/products/create', $payload);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.product_name', 'BioPac MP160')
            ->assertJsonPath('data.creator_id', $this->creator->id)
            ->assertJsonPath('data.industry_id', $this->industry->id)
            ->assertJsonPath('data.views_count', 0)
            ->assertJsonPath('data.likes_count', 0);

        $this->assertDatabaseHas('industry_products', [
            'product_name' => 'BioPac MP160',
            'creator_id' => $this->creator->id,
            'industry_id' => $this->industry->id,
            'section_id' => $this->section->id,
            'category_id' => $this->subCategory1->id,
        ]);

        // Product without product_url succeeds as product_url is nullable
        $payloadWithoutUrl = $payload;
        $payloadWithoutUrl['product_name'] = 'Product No URL';
        $payloadWithoutUrl['product_url'] = null;
        $payloadWithoutUrl['image'] = UploadedFile::fake()->image('nourl.jpg');

        $responseNoUrl = $this->actingAs($this->creator, 'api')
            ->postJson('/api/industry/products/create', $payloadWithoutUrl);

        $responseNoUrl->assertStatus(201)
            ->assertJsonPath('data.product_url', null);
    }

    public function test_feed_displays_all_tab_and_sub_category_filtering(): void
    {
        // Product in Sub-Category 1
        $prod1 = IndustryProduct::create([
            'creator_id' => $this->creator->id,
            'industry_id' => $this->industry->id,
            'network_type' => 'psychology',
            'industry_type' => 'biotechnology',
            'section_id' => $this->section->id,
            'category_id' => $this->subCategory1->id,
            'product_name' => 'Scanner X1',
            'slug' => 'scanner-x1-abc',
            'description' => 'Brain scanner description',
            'product_url' => 'https://example.com/scanner',
            'information_confirmed' => true,
            'status' => 'active',
        ]);

        // Product in Sub-Category 2
        IndustryProduct::create([
            'creator_id' => $this->creator->id,
            'industry_id' => $this->industry->id,
            'network_type' => 'psychology',
            'industry_type' => 'biotechnology',
            'section_id' => $this->section->id,
            'category_id' => $this->subCategory2->id,
            'product_name' => 'Monitoring Device Y2',
            'slug' => 'device-y2-def',
            'description' => 'Physiological device description',
            'product_url' => 'https://example.com/device',
            'information_confirmed' => true,
            'status' => 'active',
        ]);

        // 1. All tab: Filter by section_id only -> returns BOTH products!
        $allTabResponse = $this->actingAs($this->creator, 'api')
            ->getJson("/api/industry/products/feed?network_type=psychology&industry_type=biotechnology&section_id={$this->section->id}");

        $allTabResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(2, 'data');

        // 2. Specific Sub-category tab: Filter by section_id AND category_id -> returns ONLY prod1!
        $subCatResponse = $this->actingAs($this->creator, 'api')
            ->getJson("/api/industry/products/feed?network_type=psychology&industry_type=biotechnology&section_id={$this->section->id}&category_id={$this->subCategory1->id}");

        $subCatResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $prod1->id);

        // 3. Section-wise Feed on initial page load: Returns sections with tabs & products
        $sectionFeedResponse = $this->actingAs($this->creator, 'api')
            ->getJson('/api/industry/products/feed?network_type=psychology&industry_type=biotechnology');

        $sectionFeedResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.section_id', $this->section->id)
            ->assertJsonPath('data.0.section_name', $this->section->name)
            ->assertJsonCount(2, 'data.0.categories') // Brain Scanners, Physiological Monitoring Devices
            ->assertJsonCount(2, 'data.0.products');  // Both products under this section
    }

    public function test_unique_view_count_once_per_user(): void
    {
        $product = IndustryProduct::create([
            'creator_id' => $this->creator->id,
            'industry_id' => $this->industry->id,
            'network_type' => 'psychology',
            'industry_type' => 'biotechnology',
            'section_id' => $this->section->id,
            'category_id' => $this->subCategory1->id,
            'product_name' => 'View Test Product',
            'slug' => 'view-test-slug',
            'description' => 'Testing views',
            'product_url' => 'https://example.com',
            'information_confirmed' => true,
            'status' => 'active',
            'views_count' => 0,
        ]);

        $viewer = User::factory()->create();
        $viewer->assignRole('user');
        UserProfile::create(['user_id' => $viewer->id]);

        // First view by viewer -> views_count becomes 1
        $this->actingAs($viewer, 'api')
            ->getJson("/api/industry/products/{$product->id}/details")
            ->assertOk()
            ->assertJsonPath('data.views_count', 1);

        $this->assertEquals(1, $product->fresh()->views_count);

        // Second view by same viewer -> views_count remains 1 (not duplicated!)
        $this->actingAs($viewer, 'api')
            ->getJson("/api/industry/products/{$product->id}/details")
            ->assertOk()
            ->assertJsonPath('data.views_count', 1);

        $this->assertEquals(1, $product->fresh()->views_count);
    }

    public function test_like_button_toggles_like_and_records_view_if_not_viewed(): void
    {
        $product = IndustryProduct::create([
            'creator_id' => $this->creator->id,
            'industry_id' => $this->industry->id,
            'network_type' => 'psychology',
            'industry_type' => 'biotechnology',
            'section_id' => $this->section->id,
            'category_id' => $this->subCategory1->id,
            'product_name' => 'Like Test Product',
            'slug' => 'like-test-slug',
            'description' => 'Testing likes and views',
            'product_url' => 'https://example.com',
            'information_confirmed' => true,
            'status' => 'active',
            'views_count' => 0,
            'likes_count' => 0,
        ]);

        $user = User::factory()->create();
        $user->assignRole('user');
        UserProfile::create(['user_id' => $user->id]);

        // User clicks like without visiting details page
        $likeResponse = $this->actingAs($user, 'api')
            ->postJson("/api/industry/products/{$product->id}/like");

        $likeResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.is_liked', true)
            ->assertJsonPath('data.likes_count', 1)
            ->assertJsonPath('data.views_count', 1); // View was automatically counted!

        $this->assertDatabaseHas('industry_product_likes', [
            'industry_product_id' => $product->id,
            'user_id' => $user->id,
        ]);

        $this->assertDatabaseHas('industry_product_views', [
            'industry_product_id' => $product->id,
            'user_id' => $user->id,
        ]);

        // User clicks like again to unlike -> likes_count becomes 0, views_count stays 1
        $unlikeResponse = $this->actingAs($user, 'api')
            ->postJson("/api/industry/products/{$product->id}/like");

        $unlikeResponse->assertOk()
            ->assertJsonPath('data.is_liked', false)
            ->assertJsonPath('data.likes_count', 0)
            ->assertJsonPath('data.views_count', 1);
    }

    public function test_advertisement_dashboard_metrics_and_listings(): void
    {
        IndustryProduct::create([
            'creator_id' => $this->creator->id,
            'industry_id' => $this->industry->id,
            'network_type' => 'psychology',
            'industry_type' => 'biotechnology',
            'section_id' => $this->section->id,
            'category_id' => $this->subCategory1->id,
            'product_name' => 'Dash Product 1',
            'slug' => 'dash-prod-1',
            'description' => 'Desc 1',
            'product_url' => 'https://example.com',
            'information_confirmed' => true,
            'status' => 'active',
            'views_count' => 150,
            'likes_count' => 45,
        ]);

        IndustryProduct::create([
            'creator_id' => $this->creator->id,
            'industry_id' => $this->industry->id,
            'network_type' => 'psychology',
            'industry_type' => 'biotechnology',
            'section_id' => $this->section->id,
            'category_id' => $this->subCategory2->id,
            'product_name' => 'Dash Product 2',
            'slug' => 'dash-prod-2',
            'description' => 'Desc 2',
            'product_url' => 'https://example.com',
            'information_confirmed' => true,
            'status' => 'active',
            'views_count' => 50,
            'likes_count' => 15,
        ]);

        $dashResponse = $this->actingAs($this->creator, 'api')
            ->getJson('/api/industry/products/dashboard');

        $dashResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.total_products', 2)
            ->assertJsonPath('data.total_active_products', 2)
            ->assertJsonPath('data.total_likes', 60)
            ->assertJsonPath('data.total_views', 200);

        $listingsResponse = $this->actingAs($this->creator, 'api')
            ->getJson('/api/industry/products/my-listings');

        $listingsResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonCount(2, 'data');

        IndustryProduct::create([
            'creator_id' => $this->creator->id,
            'industry_id' => $this->industry->id,
            'network_type' => 'psychology',
            'industry_type' => 'biotechnology',
            'section_id' => $this->section->id,
            'category_id' => $this->subCategory2->id,
            'product_name' => 'Dash Product Inactive',
            'slug' => 'dash-prod-inactive',
            'description' => 'Desc Inactive',
            'product_url' => 'https://example.com',
            'information_confirmed' => true,
            'status' => 'inactive',
            'views_count' => 10,
            'likes_count' => 5,
        ]);

        $this->actingAs($this->creator, 'api')
            ->getJson('/api/industry/products/dashboard')
            ->assertOk()
            ->assertJsonPath('data.total_products', 3)
            ->assertJsonPath('data.total_active_products', 2);
    }

    public function test_product_survives_when_creator_deletes_account(): void
    {
        $product = IndustryProduct::create([
            'creator_id' => $this->creator->id,
            'industry_id' => $this->industry->id,
            'network_type' => 'psychology',
            'industry_type' => 'biotechnology',
            'section_id' => $this->section->id,
            'category_id' => $this->subCategory1->id,
            'product_name' => 'Persistent Product',
            'slug' => 'persistent-prod',
            'description' => 'Product survives user deletion',
            'product_url' => 'https://example.com',
            'information_confirmed' => true,
            'status' => 'active',
        ]);

        // Creator deletes account (forceDelete triggers MySQL ON DELETE SET NULL)
        $this->creator->forceDelete();

        // Product still exists in database!
        $this->assertDatabaseHas('industry_products', [
            'id' => $product->id,
            'creator_id' => null,
            'industry_id' => $this->industry->id,
        ]);

        // System Admin can still update it!
        $admin = User::factory()->create();
        $admin->assignRole(['admin', 'user']);

        $this->actingAs($admin, 'api')
            ->postJson("/api/industry/products/{$product->id}/update", [
                'product_name' => 'Persistent Product Updated by Admin',
            ])
            ->assertOk()
            ->assertJsonPath('data.product_name', 'Persistent Product Updated by Admin');
    }

    public function test_destroy_deletes_product_and_removes_image_from_storage(): void
    {
        Storage::fake('public');
        $imagePath = 'products/sample_product_to_delete.webp';
        Storage::disk('public')->put($imagePath, 'dummy image content');

        $product = IndustryProduct::create([
            'creator_id' => $this->creator->id,
            'industry_id' => $this->industry->id,
            'network_type' => 'psychology',
            'industry_type' => 'biotechnology',
            'section_id' => $this->section->id,
            'category_id' => $this->subCategory1->id,
            'product_name' => 'Delete Image Product',
            'slug' => 'delete-img-prod',
            'description' => 'Test image deletion on destroy',
            'product_url' => 'https://example.com',
            'image' => $imagePath,
            'information_confirmed' => true,
            'status' => 'active',
        ]);

        $this->assertTrue(Storage::disk('public')->exists($imagePath));

        $response = $this->actingAs($this->creator, 'api')
            ->deleteJson("/api/industry/products/{$product->id}/delete");

        $response->assertOk()
            ->assertJsonPath('success', true);

        // Product is soft deleted
        $this->assertSoftDeleted('industry_products', ['id' => $product->id]);

        // Image file is completely removed from storage
        $this->assertFalse(Storage::disk('public')->exists($imagePath));
    }

    public function test_unique_6_digit_product_id_generated_and_trackable(): void
    {
        $file = UploadedFile::fake()->image('scanner.jpg', 600, 600);

        // 1. Create product via API
        $createResponse = $this->actingAs($this->creator, 'api')
            ->postJson('/api/industry/products/create', [
                'network_type' => 'psychology',
                'industry_type' => 'biotechnology',
                'section_id' => $this->section->id,
                'category_id' => $this->subCategory1->id,
                'product_name' => 'Trackable 6-digit Product',
                'description' => 'Product with 6 digit unique tracking ID',
                'product_url' => 'https://example.com/item',
                'image' => $file,
                'information_confirmed' => true,
            ]);

        $createResponse->assertCreated()
            ->assertJsonPath('success', true);

        $productId = $createResponse->json('data.product_id');

        // Verify product_id starts with industry_id and has 6 chars total for small industry_ids
        $this->assertNotNull($productId);
        $this->assertEquals(6, strlen((string) $productId));
        $this->assertStringStartsWith((string) $this->industry->id, (string) $productId);

        // Verify generator scales to 7 chars when industry_id has 4 digits
        $fourDigitIndustryCode = IndustryProduct::generateUniqueProductId(1000);
        $this->assertEquals(7, strlen($fourDigitIndustryCode));
        $this->assertStringStartsWith('1000', $fourDigitIndustryCode);

        // 2. Fetch details using the 6-digit product_id
        $detailsResponse = $this->actingAs($this->creator, 'api')
            ->getJson("/api/industry/products/{$productId}/details");

        $detailsResponse->assertOk()
            ->assertJsonPath('data.product_id', $productId)
            ->assertJsonPath('data.product_name', 'Trackable 6-digit Product');

        // 3. Toggle like using the 6-digit product_id
        $likeResponse = $this->actingAs($this->creator, 'api')
            ->postJson("/api/industry/products/{$productId}/like");

        $likeResponse->assertOk()
            ->assertJsonPath('data.is_liked', true);

        // 4. Search by the 6-digit product_id in feed
        $feedSearchResponse = $this->actingAs($this->creator, 'api')
            ->getJson("/api/industry/products/feed?network_type=psychology&industry_type=biotechnology&search={$productId}");

        $feedSearchResponse->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_id', $productId);
    }

    public function test_poc_fields_can_be_stored_retrieved_and_updated(): void
    {
        $file = UploadedFile::fake()->image('poc_test.jpg', 600, 600);

        // 1. Create with POC fields
        $createResponse = $this->actingAs($this->creator, 'api')
            ->postJson('/api/industry/products/create', [
                'network_type' => 'psychology',
                'industry_type' => 'biotechnology',
                'section_id' => $this->section->id,
                'category_id' => $this->subCategory1->id,
                'product_name' => 'POC Product Test',
                'description' => 'Test with Person of Contact',
                'product_url' => 'https://example.com/item',
                'image' => $file,
                'poc_name' => 'Sheikh Muhammad Ashik',
                'poc_email' => 'smashik@company.com',
                'poc_phone' => '+1 234 5678 87',
                'information_confirmed' => true,
            ]);

        $createResponse->assertCreated()
            ->assertJsonPath('success', true);

        $productId = $createResponse->json('data.id');

        $this->assertDatabaseHas('industry_products', [
            'id' => $productId,
            'poc_name' => 'Sheikh Muhammad Ashik',
            'poc_email' => 'smashik@company.com',
            'poc_phone' => '+1 234 5678 87',
        ]);

        // 2. Details response contains POC fields
        $detailsResponse = $this->actingAs($this->creator, 'api')
            ->getJson("/api/industry/products/{$productId}/details");

        $detailsResponse->assertOk()
            ->assertJsonPath('data.poc_name', 'Sheikh Muhammad Ashik')
            ->assertJsonPath('data.poc_email', 'smashik@company.com')
            ->assertJsonPath('data.poc_phone', '+1 234 5678 87');

        // 3. Update POC fields
        $updateResponse = $this->actingAs($this->creator, 'api')
            ->postJson("/api/industry/products/{$productId}/update", [
                'poc_name' => 'Updated Contact Person',
                'poc_email' => 'updated@company.com',
                'poc_phone' => '+880 1712 345678',
            ]);

        $updateResponse->assertOk()
            ->assertJsonPath('data.poc_name', 'Updated Contact Person')
            ->assertJsonPath('data.poc_email', 'updated@company.com')
            ->assertJsonPath('data.poc_phone', '+880 1712 345678');

        $this->assertDatabaseHas('industry_products', [
            'id' => $productId,
            'poc_name' => 'Updated Contact Person',
            'poc_email' => 'updated@company.com',
            'poc_phone' => '+880 1712 345678',
        ]);
    }

    public function test_dropdown_sections_and_section_categories_for_dependent_dropdowns(): void
    {
        // 1. Get plain sections list
        $sectionsResponse = $this->actingAs($this->creator, 'api')
            ->getJson('/api/industry/products/sections?network_type=psychology&industry_type=biotechnology');

        $sectionsResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonFragment([
                'id' => $this->section->id,
                'name' => $this->section->name,
            ]);

        // 2. Reject publications as industry_type
        $invalidTypeResponse = $this->actingAs($this->creator, 'api')
            ->getJson('/api/industry/products/sections?network_type=psychology&industry_type=publications');

        $invalidTypeResponse->assertUnprocessable()
            ->assertJsonValidationErrors(['industry_type']);

        // 3. Get categories for a specific section
        $sectionCatResponse = $this->actingAs($this->creator, 'api')
            ->getJson("/api/industry/products/sections/{$this->section->id}/categories");

        $sectionCatResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.section_id', $this->section->id)
            ->assertJsonCount(2, 'data.categories');
    }

    public function test_update_product_status_route(): void
    {
        $product = IndustryProduct::create([
            'creator_id' => $this->creator->id,
            'industry_id' => $this->industry->id,
            'network_type' => 'psychology',
            'industry_type' => 'biotechnology',
            'section_id' => $this->section->id,
            'category_id' => $this->subCategory1->id,
            'product_name' => 'Status Test Product',
            'slug' => 'status-test-product',
            'description' => 'Product to test status updates.',
            'image' => 'products/sample.jpg',
            'status' => 'active',
        ]);

        // 1. Set draft status via advertisements prefix (PATCH)
        $draftResponse = $this->actingAs($this->creator, 'api')
            ->patchJson("/api/industry/products/{$product->id}/status", [
                'status' => 'draft',
            ]);

        $draftResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'draft');

        $this->assertEquals('draft', $product->fresh()->status);

        // 2. Set inactive via advertisements prefix using unique product_id (POST)
        $inactiveResponse = $this->actingAs($this->creator, 'api')
            ->postJson("/api/industry/products/{$product->product_id}/status", [
                'status' => 'inactive',
            ]);

        $inactiveResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'inactive');

        $this->assertEquals('inactive', $product->fresh()->status);

        // 3. Reactivate back to active
        $activeResponse = $this->actingAs($this->creator, 'api')
            ->patchJson("/api/industry/products/{$product->id}/status", [
                'status' => 'active',
            ]);

        $activeResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.status', 'active');

        $this->assertEquals('active', $product->fresh()->status);

        // 4. Reject paused or invalid status
        $invalidResponse = $this->actingAs($this->creator, 'api')
            ->patchJson("/api/industry/products/{$product->id}/status", [
                'status' => 'paused',
            ]);

        $invalidResponse->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        // 5. Unauthorized user from another company
        $otherCreator = User::factory()->create(['is_verified' => true]);
        $unauthorizedResponse = $this->actingAs($otherCreator, 'api')
            ->patchJson("/api/industry/products/{$product->id}/status", [
                'status' => 'inactive',
            ]);

        $unauthorizedResponse->assertForbidden();

        // 6. Non-existing product returns 404
        $notFoundResponse = $this->actingAs($this->creator, 'api')
            ->patchJson('/api/industry/products/999999/status', [
                'status' => 'inactive',
            ]);

        $notFoundResponse->assertNotFound();
    }

    public function test_section_feed_limits_to_6_products_and_show_all_returns_all_products_with_categories(): void
    {
        // Create 8 products in section
        for ($i = 1; $i <= 8; $i++) {
            IndustryProduct::create([
                'creator_id' => $this->creator->id,
                'industry_id' => $this->industry->id,
                'network_type' => 'psychology',
                'industry_type' => 'biotechnology',
                'section_id' => $this->section->id,
                'category_id' => $i % 2 === 0 ? $this->subCategory1->id : $this->subCategory2->id,
                'product_name' => "Batch Product {$i}",
                'slug' => "batch-product-{$i}-".uniqid(),
                'description' => "Description for batch product {$i}",
                'status' => 'active',
            ]);
        }

        // 1. Initial Page Load Feed: Returns section with max 6 products, categories, total_products: 8, has_more: true
        $feedResponse = $this->actingAs($this->creator, 'api')
            ->getJson('/api/industry/product-feed?network_type=psychology&industry_type=biotechnology');

        $feedResponse->assertOk()
            ->assertJsonPath('success', true);

        $sectionData = collect($feedResponse->json('data'))->firstWhere('section_id', $this->section->id);
        $this->assertNotNull($sectionData);
        $this->assertCount(2, $sectionData['categories']);
        $this->assertCount(6, $sectionData['products']); // Max 6 products
        $this->assertEquals(8, $sectionData['total_products']);
        $this->assertTrue($sectionData['has_more']);

        // 2. Click "show All" on this section: Returns section info, categories, and products with cursor pagination
        $showAllResponse = $this->actingAs($this->creator, 'api')
            ->getJson("/api/industry/product-feed?network_type=psychology&industry_type=biotechnology&section_id={$this->section->id}");

        $showAllResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('section_id', $this->section->id)
            ->assertJsonPath('section_name', $this->section->name)
            ->assertJsonCount(2, 'categories')
            ->assertJsonCount(8, 'data')     // All 8 products returned under default per_page (12)
            ->assertJsonPath('total_products', 8)
            ->assertJsonPath('pagination.has_more_pages', false)
            ->assertJsonPath('pagination.next_cursor', null);

        // 3. Cursor pagination: Request with per_page=4 -> returns first 4 items with next_cursor
        $page1Response = $this->actingAs($this->creator, 'api')
            ->getJson("/api/industry/product-feed?network_type=psychology&industry_type=biotechnology&section_id={$this->section->id}&per_page=4");

        $page1Response->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('pagination.per_page', 4)
            ->assertJsonPath('pagination.has_more_pages', true);

        $nextCursor = $page1Response->json('pagination.next_cursor');
        $this->assertNotEmpty($nextCursor);

        // Request next page using next_cursor -> returns remaining 4 items
        $page2Response = $this->actingAs($this->creator, 'api')
            ->getJson("/api/industry/product-feed?network_type=psychology&industry_type=biotechnology&section_id={$this->section->id}&per_page=4&cursor={$nextCursor}");

        $page2Response->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('pagination.per_page', 4)
            ->assertJsonPath('pagination.has_more_pages', false)
            ->assertJsonPath('pagination.next_cursor', null);

        $this->assertNotEmpty($page2Response->json('pagination.prev_cursor'));
    }

    public function test_product_feed_searches_by_product_name_and_id_but_ignores_description(): void
    {
        $uniqueWordInDesc = 'XylophoneKeywordOnlyInDescription';
        $product = IndustryProduct::create([
            'creator_id' => $this->creator->id,
            'industry_id' => $this->industry->id,
            'section_id' => $this->section->id,
            'category_id' => $this->subCategory1->id,
            'network_type' => 'psychology',
            'industry_type' => 'biotechnology',
            'product_name' => 'Galvanic Skin Sensor G2',
            'product_id' => '99SKIN',
            'slug' => 'galvanic-skin-sensor-g2',
            'description' => "This device contains {$uniqueWordInDesc} inside its text.",
            'status' => 'active',
            'information_confirmed' => true,
        ]);

        // 1. Search by product_name: matches
        $nameSearch = $this->actingAs($this->creator, 'api')
            ->getJson('/api/industry/product-feed?network_type=psychology&industry_type=biotechnology&search=Galvanic')
            ->assertOk();
        $this->assertTrue(collect($nameSearch->json('data'))->contains('id', $product->id));

        // 2. Search by product_id: matches
        $idSearch = $this->actingAs($this->creator, 'api')
            ->getJson('/api/industry/product-feed?network_type=psychology&industry_type=biotechnology&search=99SKIN')
            ->assertOk();
        $this->assertTrue(collect($idSearch->json('data'))->contains('id', $product->id));

        // 3. Search by description keyword: MUST NOT MATCH (description search removed for 1M+ scale)
        $descSearch = $this->actingAs($this->creator, 'api')
            ->getJson("/api/industry/product-feed?network_type=psychology&industry_type=biotechnology&search={$uniqueWordInDesc}")
            ->assertOk();
        $this->assertFalse(collect($descSearch->json('data'))->contains('id', $product->id));

        // 4. Search with section_id specified: matches
        $sectionSearch = $this->actingAs($this->creator, 'api')
            ->getJson("/api/industry/product-feed?network_type=psychology&industry_type=biotechnology&section_id={$this->section->id}&search=Galvanic")
            ->assertOk();
        $this->assertTrue(collect($sectionSearch->json('data'))->contains('id', $product->id));

        // 5. Search on alias routes (/api/industry/feed and /api/industry/products/feed): both work identically
        $alias1 = $this->actingAs($this->creator, 'api')
            ->getJson('/api/industry/feed?network_type=psychology&industry_type=biotechnology&search=Galvanic')
            ->assertOk();
        $this->assertTrue(collect($alias1->json('data'))->contains('id', $product->id));

        $alias2 = $this->actingAs($this->creator, 'api')
            ->getJson('/api/industry/products/feed?network_type=psychology&industry_type=biotechnology&search=Galvanic')
            ->assertOk();
        $this->assertTrue(collect($alias2->json('data'))->contains('id', $product->id));
    }

    public function test_my_listings_orders_products_chronologically_with_newest_first_even_when_older_is_boosted(): void
    {
        $olderBoosted = IndustryProduct::create([
            'creator_id' => $this->creator->id,
            'industry_id' => $this->industry->id,
            'network_type' => 'psychology',
            'industry_type' => 'biotechnology',
            'section_id' => $this->section->id,
            'category_id' => $this->subCategory1->id,
            'product_name' => 'Older Boosted Product',
            'slug' => 'older-boosted-product',
            'description' => 'Older boosted product',
            'product_url' => 'https://example.com',
            'information_confirmed' => true,
            'status' => 'active',
            'is_boosted' => true,
            'boost_expires_at' => now()->addDays(2),
        ]);
        $olderBoosted->forceFill(['created_at' => now()->subDay()])->saveQuietly();

        $newestOrganic = IndustryProduct::create([
            'creator_id' => $this->creator->id,
            'industry_id' => $this->industry->id,
            'network_type' => 'psychology',
            'industry_type' => 'biotechnology',
            'section_id' => $this->section->id,
            'category_id' => $this->subCategory2->id,
            'product_name' => "Vin's Test Product",
            'slug' => 'vins-test-product',
            'description' => 'Newly created product',
            'product_url' => 'https://example.com',
            'information_confirmed' => true,
            'status' => 'active',
            'is_boosted' => false,
        ]);

        $response = $this->actingAs($this->creator, 'api')
            ->getJson('/api/industry/products/my-listings')
            ->assertOk();

        $this->assertSame($newestOrganic->id, $response->json('data.0.id'));
        $this->assertSame($olderBoosted->id, $response->json('data.1.id'));
    }

    public function test_my_listings_filters_by_network_type(): void
    {
        $psychologyProduct = IndustryProduct::create([
            'creator_id' => $this->creator->id,
            'industry_id' => $this->industry->id,
            'network_type' => 'psychology',
            'industry_type' => 'biotechnology',
            'section_id' => $this->section->id,
            'category_id' => $this->subCategory1->id,
            'product_name' => 'Psychology Filter Item',
            'slug' => 'psychology-filter-item',
            'description' => 'Psychology item description',
            'product_url' => 'https://example.com',
            'information_confirmed' => true,
            'status' => 'active',
        ]);

        $neuroscienceProduct = IndustryProduct::create([
            'creator_id' => $this->creator->id,
            'industry_id' => $this->industry->id,
            'network_type' => 'neuroscience',
            'industry_type' => 'psychotropics',
            'section_id' => $this->section->id,
            'category_id' => $this->subCategory2->id,
            'product_name' => 'Neuroscience Filter Item',
            'slug' => 'neuroscience-filter-item',
            'description' => 'Neuroscience item description',
            'product_url' => 'https://example.com',
            'information_confirmed' => true,
            'status' => 'active',
        ]);

        $psychologyResponse = $this->actingAs($this->creator, 'api')
            ->getJson('/api/industry/products/my-listings?network_type=psychology')
            ->assertOk();

        $psychologyIds = collect($psychologyResponse->json('data'))->pluck('id');
        $this->assertTrue($psychologyIds->contains($psychologyProduct->id));
        $this->assertFalse($psychologyIds->contains($neuroscienceProduct->id));

        $neuroscienceResponse = $this->actingAs($this->creator, 'api')
            ->getJson('/api/industry/products/my-listings?network_type=neuroscience')
            ->assertOk();

        $neuroscienceIds = collect($neuroscienceResponse->json('data'))->pluck('id');
        $this->assertTrue($neuroscienceIds->contains($neuroscienceProduct->id));
        $this->assertFalse($neuroscienceIds->contains($psychologyProduct->id));
    }
}
