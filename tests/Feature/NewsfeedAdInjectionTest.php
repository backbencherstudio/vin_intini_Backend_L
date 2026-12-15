<?php

use App\Enums\AdCampaignStatus;
use App\Models\AdCampaign;
use App\Models\AdImpression;
use App\Models\BoostPackage;
use App\Models\Industry;
use App\Models\IndustryCategory;
use App\Models\IndustryProduct;
use App\Models\IndustrySections;
use App\Models\Post;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Advertising\FairPlayAdRotationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('public');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);

    $this->user = User::factory()->create(['is_verified' => true]);
    $this->user->assignRole('user');
    UserProfile::create([
        'user_id' => $this->user->id,
        'privacy_profile_activity' => 'everyone',
    ]);

    $this->industry = Industry::create([
        'created_by' => $this->user->id,
        'name' => 'NeuroTech Labs',
        'slug' => 'neurotech-labs',
        'industry' => 'biotechnology',
        'tagline' => 'Advanced Brain-Computer Interfaces',
    ]);

    $this->section = IndustrySections::create([
        'name' => 'Neuro Devices',
        'network_type' => 'psychology',
        'industry_type' => 'biotechnology',
    ]);

    $this->category = IndustryCategory::create([
        'section_id' => $this->section->id,
        'category_name' => 'BCI Headsets',
    ]);

    $this->packageStarter = BoostPackage::create([
        'name' => '7-Day Starter Boost',
        'target_entity' => 'product',
        'duration_days' => 7,
        'price' => 19.99,
        'badge' => 'Sponsored',
        'priority_weight' => 1,
        'status' => 'active',
    ]);

    $this->packagePro = BoostPackage::create([
        'name' => '30-Day Pro Boost',
        'target_entity' => 'product',
        'duration_days' => 30,
        'price' => 69.99,
        'badge' => 'Top Reach',
        'priority_weight' => 3,
        'status' => 'active',
    ]);
});

function createNewsfeedProduct(array $overrides = []): IndustryProduct
{
    static $counter = 1;
    $counter++;

    return IndustryProduct::create(array_merge([
        'creator_id' => test()->user->id,
        'industry_id' => test()->industry->id,
        'section_id' => test()->section->id,
        'category_id' => test()->category->id,
        'network_type' => 'psychology',
        'industry_type' => 'biotechnology',
        'product_name' => 'BCI Wireless Headset #'.$counter,
        'slug' => 'bci-wireless-headset-'.$counter,
        'description' => 'Breakthrough 64-channel EEG device for neuroscience researchers.',
        'price' => 2499.00,
        'status' => 'active',
        'is_boosted' => true,
        'boost_expires_at' => now()->addDays(7),
    ], $overrides));
}

test('newsfeed returns regular posts unmodified when no boosted ad campaigns exist', function (): void {
    // Create 6 public posts
    for ($i = 1; $i <= 6; $i++) {
        Post::create([
            'user_id' => $this->user->id,
            'description' => "Post #{$i} content",
            'visibility' => 'public',
        ]);
    }

    $response = $this->actingAs($this->user, 'api')
        ->getJson('/api/newsfeed');

    $response->assertOk()
        ->assertJson(['success' => true]);

    $data = $response->json('data');
    expect($data)->toHaveCount(6);

    // Verify all posts have is_sponsored = false
    foreach ($data as $item) {
        expect($item['is_sponsored'])->toBeFalse();
    }
});

test('active boosted product ad is injected at slot 4 with sponsored badge and metrics tracked', function (): void {
    // Create 6 posts so feed qualifies for first ad slot (>= 4 posts)
    for ($i = 1; $i <= 6; $i++) {
        Post::create([
            'user_id' => $this->user->id,
            'description' => "Post #{$i} content",
            'visibility' => 'public',
        ]);
    }

    $advertiser = User::factory()->create(['is_verified' => true]);
    $advertiser->assignRole('user');
    UserProfile::create(['user_id' => $advertiser->id, 'privacy_profile_activity' => 'everyone']);
    $this->industry->update(['created_by' => $advertiser->id]);

    $product = createNewsfeedProduct([
        'creator_id' => $advertiser->id,
        'industry_id' => $this->industry->id,
        'product_name' => 'BCI Wireless Headset Pro',
        'slug' => 'bci-wireless-headset-pro',
    ]);

    $campaign = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $product->id,
        'user_id' => $advertiser->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->packageStarter->id,
        'ad_type' => 'product',
        'network_type' => 'both',
        'placements' => ['marketplace', 'newsfeed'],
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'starts_at' => now(),
        'ends_at' => now()->addDays(7),
        'status' => AdCampaignStatus::ACTIVE,
    ]);

    $response = $this->actingAs($this->user, 'api')
        ->getJson('/api/newsfeed');

    $response->assertOk();
    $data = $response->json('data');

    // 6 regular posts + 1 injected sponsored card = 7 items
    expect($data)->toHaveCount(7);

    // Slot 4 (index 4 = 5th item in feed) must be the sponsored product card
    $injectedAd = $data[4];
    expect($injectedAd['is_sponsored'])->toBeTrue()
        ->and($injectedAd['ad_campaign_id'])->toBe($campaign->id)
        ->and($injectedAd['ad_type'])->toBe('product')
        ->and($injectedAd['title'])->toBe('BCI Wireless Headset Pro')
        ->and($injectedAd['cta_text'])->toBe('View Product')
        ->and($injectedAd['industry']['name'])->toBe('NeuroTech Labs')
        ->and($injectedAd['industry']['is_following'])->toBeFalse()
        ->and(array_key_exists('company', $injectedAd))->toBeFalse()
        ->and(array_key_exists('unique_views_count', $injectedAd))->toBeFalse();

    // Verify blind feed fetch does NOT record impression (enforcing client-side IAB viewable standard)
    $this->assertDatabaseMissing('ad_impressions', [
        'ad_campaign_id' => $campaign->id,
        'user_id' => $this->user->id,
        'placement' => 'newsfeed',
    ]);
    expect($campaign->fresh()->total_impressions)->toBe(0)
        ->and($product->fresh()->impressions_count)->toBe(0);

    // Client reports verified viewable impression via POST /api/advertisements/impressions
    $this->actingAs($this->user, 'api')
        ->postJson('/api/advertisements/impressions', [
            'campaign_ids' => [$campaign->id],
            'placement' => 'newsfeed',
        ])
        ->assertOk();

    // Now verify impression recorded in ad_impressions table
    $this->assertDatabaseHas('ad_impressions', [
        'ad_campaign_id' => $campaign->id,
        'user_id' => $this->user->id,
        'placement' => 'newsfeed',
        'viewed_date' => today()->toDateString(),
    ]);

    expect($campaign->fresh()->total_impressions)->toBe(1)
        ->and($product->fresh()->impressions_count)->toBe(1);
});

test('session deduplication prevents same campaign from appearing twice in the same feed page', function (): void {
    // Create 15 posts (enough for 2 ad slots: slot 4 and slot 13)
    for ($i = 1; $i <= 15; $i++) {
        Post::create([
            'user_id' => $this->user->id,
            'description' => "Post #{$i} content",
            'visibility' => 'public',
        ]);
    }

    $product = createNewsfeedProduct([
        'product_name' => 'Single Active Product',
        'slug' => 'single-active-product',
    ]);

    $campaign = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $product->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->packageStarter->id,
        'ad_type' => 'product',
        'network_type' => 'both',
        'placements' => ['newsfeed'],
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'starts_at' => now(),
        'ends_at' => now()->addDays(7),
        'status' => AdCampaignStatus::ACTIVE,
    ]);

    $response = $this->actingAs($this->user, 'api')
        ->getJson('/api/newsfeed?per_page=20');

    $response->assertOk();
    $data = $response->json('data');

    // Count how many times this campaign was injected
    $adOccurrences = collect($data)->filter(fn ($item): bool => ($item['is_sponsored'] ?? false) && $item['ad_campaign_id'] === $campaign->id);
    expect($adOccurrences)->toHaveCount(1); // Exactly 1, NOT duplicated!
});

test('fair play rotation prioritizes under-served campaigns over over-served campaigns', function (): void {
    $rotationService = app(FairPlayAdRotationService::class);

    $productA = createNewsfeedProduct([
        'product_name' => 'Over-served Product A',
        'slug' => 'product-a',
    ]);

    $productB = createNewsfeedProduct([
        'product_name' => 'Under-served Product B',
        'slug' => 'product-b',
    ]);

    // Campaign A has already received 800 impressions
    $campaignA = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $productA->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->packageStarter->id,
        'ad_type' => 'product',
        'network_type' => 'both',
        'placements' => ['newsfeed'],
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'starts_at' => now(),
        'ends_at' => now()->addDays(7),
        'status' => AdCampaignStatus::ACTIVE,
        'total_impressions' => 800,
    ]);

    // Campaign B has only received 5 impressions
    $campaignB = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $productB->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->packageStarter->id,
        'ad_type' => 'product',
        'network_type' => 'both',
        'placements' => ['newsfeed'],
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'starts_at' => now(),
        'ends_at' => now()->addDays(7),
        'status' => AdCampaignStatus::ACTIVE,
        'total_impressions' => 5,
    ]);

    // Rotation should pick Campaign B because its delivered impression ratio is far lower
    $chosenCampaign = $rotationService->resolveAdForFeed('product', 'both', 'newsfeed');
    expect($chosenCampaign->id)->toBe($campaignB->id);
});

test('frequency capping prevents showing the same ad to a user who reached max daily impressions', function (): void {
    $rotationService = app(FairPlayAdRotationService::class);

    $product = createNewsfeedProduct([
        'product_name' => 'High Frequency Product',
        'slug' => 'high-frequency-product',
    ]);

    $campaign = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $product->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->packageStarter->id,
        'ad_type' => 'product',
        'network_type' => 'both',
        'placements' => ['newsfeed'],
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'starts_at' => now(),
        'ends_at' => now()->addDays(7),
        'status' => AdCampaignStatus::ACTIVE,
        'total_impressions' => 5,
    ]);

    // Log 5 impressions today for this user (reaches max_daily_impressions_per_user = 5)
    for ($i = 0; $i < 5; $i++) {
        AdImpression::create([
            'ad_campaign_id' => $campaign->id,
            'boostable_type' => IndustryProduct::class,
            'boostable_id' => $product->id,
            'user_id' => $this->user->id,
            'placement' => 'newsfeed',
            'viewed_date' => today(),
        ]);
    }

    // Because user already saw this campaign 5 times today, it should be excluded to prevent ad fatigue
    $resolved = $rotationService->resolveAdForFeed('product', 'both', 'newsfeed', [], $this->user->id);
    expect($resolved)->toBeNull();

    // But for a different user, it should still be served
    $differentUser = User::factory()->create(['is_verified' => true]);
    $resolvedForDifferentUser = $rotationService->resolveAdForFeed('product', 'both', 'newsfeed', [], $differentUser->id);
    expect($resolvedForDifferentUser?->id)->toBe($campaign->id);

    // User who viewed 5 times on marketplace (industry_product_feed) is NOT blocked in newsfeed
    $marketplaceUser = User::factory()->create(['is_verified' => true]);
    for ($i = 0; $i < 5; $i++) {
        AdImpression::create([
            'ad_campaign_id' => $campaign->id,
            'boostable_type' => IndustryProduct::class,
            'boostable_id' => $product->id,
            'user_id' => $marketplaceUser->id,
            'placement' => 'industry_product_feed',
            'viewed_date' => today(),
        ]);
    }
    $resolvedForMarketplaceUser = $rotationService->resolveAdForFeed('product', 'both', 'newsfeed', [], $marketplaceUser->id);
    expect($resolvedForMarketplaceUser?->id)->toBe($campaign->id);
});

test('paused and expired campaigns are never served in newsfeed', function (): void {
    $rotationService = app(FairPlayAdRotationService::class);

    $product = createNewsfeedProduct([
        'product_name' => 'Inactive Campaign Product',
        'slug' => 'inactive-campaign-product',
    ]);

    // 1. Paused campaign
    $pausedCampaign = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $product->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->packageStarter->id,
        'ad_type' => 'product',
        'network_type' => 'both',
        'placements' => ['newsfeed'],
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'starts_at' => now()->subDays(2),
        'ends_at' => now()->addDays(5),
        'status' => AdCampaignStatus::PAUSED,
        'paused_at' => now()->subDays(1),
    ]);

    expect($rotationService->resolveAdForFeed('product', 'both', 'newsfeed'))->toBeNull();

    // 2. Expired campaign
    $pausedCampaign->update([
        'status' => AdCampaignStatus::ACTIVE,
        'paused_at' => null,
        'ends_at' => now()->subMinute(), // In the past!
    ]);

    expect($rotationService->resolveAdForFeed('product', 'both', 'newsfeed'))->toBeNull();
});

test('ad rotation alternates campaigns across consecutive feed batches using excludeCampaignIds and sliding window round-robin', function (): void {
    $rotationService = app(FairPlayAdRotationService::class);

    $productA = createNewsfeedProduct(['product_name' => 'Rotating Product A', 'slug' => 'rotating-product-a']);
    $productB = createNewsfeedProduct(['product_name' => 'Rotating Product B', 'slug' => 'rotating-product-b']);

    $campaignA = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $productA->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->packageStarter->id,
        'ad_type' => 'product',
        'network_type' => 'both',
        'placements' => ['newsfeed'],
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'starts_at' => now(),
        'ends_at' => now()->addDays(7),
        'status' => AdCampaignStatus::ACTIVE,
        'total_impressions' => 10,
    ]);

    $campaignB = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $productB->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->packageStarter->id,
        'ad_type' => 'product',
        'network_type' => 'both',
        'placements' => ['newsfeed'],
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'starts_at' => now(),
        'ends_at' => now()->addDays(7),
        'status' => AdCampaignStatus::ACTIVE,
        'total_impressions' => 20,
    ]);

    // Batch 1: no seen campaigns -> Campaign A selected (lower impressions 10 vs 20)
    $batch1 = $rotationService->resolveAdForFeed('product', 'both', 'newsfeed', []);
    expect($batch1->id)->toBe($campaignA->id);

    // Batch 2: Campaign A is excluded -> Campaign B selected!
    $batch2 = $rotationService->resolveAdForFeed('product', 'both', 'newsfeed', [$campaignA->id]);
    expect($batch2->id)->toBe($campaignB->id);

    // Batch 3: Both campaigns have been seen ([A, B]) -> Sliding window excludes B -> Campaign A rotates back!
    $batch3 = $rotationService->resolveAdForFeed('product', 'both', 'newsfeed', [$campaignA->id, $campaignB->id]);
    expect($batch3->id)->toBe($campaignA->id);

    // Batch 4: Seen is [A, B, A] -> Sliding window excludes A -> Campaign B rotates back!
    $batch4 = $rotationService->resolveAdForFeed('product', 'both', 'newsfeed', [$campaignA->id, $campaignB->id, $campaignA->id]);
    expect($batch4->id)->toBe($campaignB->id);
});

test('newsfeed injects boosted premium user publication with live status and includes creator info', function (): void {
    for ($i = 1; $i <= 5; $i++) {
        Post::create([
            'user_id' => $this->user->id,
            'description' => "Feed post #{$i}",
            'visibility' => 'public',
        ]);
    }

    $premiumPub = \App\Models\Publication::create([
        'creator_id' => $this->user->id,
        'industry_id' => null,
        'network_type' => 'neuroscience',
        'publication_type' => \App\Models\Publication::TYPE_STUDENT_RESEARCH,
        'publication_focus' => 'Counseling',
        'title' => 'Premium Boosted Neuroscience Paper',
        'slug' => 'premium-boosted-neuroscience-paper',
        'authors' => ['Dr. Niaz', 'Tajul Islam'],
        'abstract' => 'Clinical cognitive neuroscience abstract.',
        'website_url' => 'https://example.org/paper',
        'information_confirmed' => true,
        'status' => \App\Models\Publication::STATUS_PUBLISHED,
        'is_boosted' => true,
        'boost_expires_at' => now()->addDays(7),
    ]);

    $inactivePub = \App\Models\Publication::create([
        'creator_id' => $this->user->id,
        'industry_id' => null,
        'network_type' => 'psychology',
        'publication_type' => \App\Models\Publication::TYPE_STUDENT_RESEARCH,
        'title' => 'Inactive Boosted Paper',
        'slug' => 'inactive-boosted-paper',
        'authors' => ['Author Two'],
        'abstract' => 'Should never inject when inactive.',
        'information_confirmed' => true,
        'status' => \App\Models\Publication::STATUS_INACTIVE,
        'is_boosted' => true,
        'boost_expires_at' => now()->addDays(7),
    ]);

    AdCampaign::create([
        'boostable_type' => \App\Models\Publication::class,
        'boostable_id' => $premiumPub->id,
        'user_id' => $this->user->id,
        'industry_id' => null,
        'boost_package_id' => $this->packageStarter->id,
        'ad_type' => 'publication',
        'network_type' => 'neuroscience',
        'placements' => ['product_feed', 'newsfeed'],
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'starts_at' => now(),
        'ends_at' => now()->addDays(7),
        'status' => AdCampaignStatus::ACTIVE,
        'total_impressions' => 0,
    ]);

    AdCampaign::create([
        'boostable_type' => \App\Models\Publication::class,
        'boostable_id' => $inactivePub->id,
        'user_id' => $this->user->id,
        'industry_id' => null,
        'boost_package_id' => $this->packageStarter->id,
        'ad_type' => 'publication',
        'network_type' => 'psychology',
        'placements' => ['product_feed', 'newsfeed'],
        'amount_paid' => 19.99,
        'currency' => 'USD',
        'duration_days' => 7,
        'starts_at' => now(),
        'ends_at' => now()->addDays(7),
        'status' => AdCampaignStatus::ACTIVE,
        'total_impressions' => 0,
    ]);

    $response = $this->actingAs($this->user, 'api')
        ->getJson('/api/newsfeed');

    $response->assertOk()->assertJson(['success' => true]);

    $sponsored = collect($response->json('data'))->where('is_sponsored', true)->values();
    expect($sponsored)->toHaveCount(1);
    expect($sponsored->first()['ad_type'])->toBe('publication')
        ->and($sponsored->first()['title'])->toBe('Premium Boosted Neuroscience Paper')
        ->and($sponsored->first()['industry'])->toBeNull()
        ->and($sponsored->first()['creator']['id'])->toBe($this->user->id);
});
