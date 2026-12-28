<?php

use App\Enums\AdCampaignStatus;
use App\Models\AdCampaign;
use App\Models\AdClick;
use App\Models\AdImpression;
use App\Models\BoostPackage;
use App\Models\Industry;
use App\Models\IndustryCategory;
use App\Models\IndustryProduct;
use App\Models\IndustrySections;
use App\Models\User;
use App\Models\UserProfile;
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

    $this->viewer = User::factory()->create(['is_verified' => true]);
    $this->viewer->assignRole('user');
    UserProfile::create([
        'user_id' => $this->viewer->id,
        'privacy_profile_activity' => 'everyone',
    ]);

    $this->industry = Industry::create([
        'created_by' => $this->user->id,
        'name' => 'Ad Tracking Co',
        'slug' => 'ad-tracking-co',
        'industry' => 'biotechnology',
    ]);

    $this->section = IndustrySections::create([
        'name' => 'Tracking Devices',
        'network_type' => 'psychology',
        'industry_type' => 'biotechnology',
    ]);

    $this->category = IndustryCategory::create([
        'section_id' => $this->section->id,
        'category_name' => 'Sensors',
    ]);

    $this->package = BoostPackage::create([
        'name' => '7-Day Starter Boost',
        'target_entity' => 'product',
        'duration_days' => 7,
        'price' => 19.99,
        'status' => 'active',
    ]);

    $this->product = IndustryProduct::create([
        'creator_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'section_id' => $this->section->id,
        'category_id' => $this->category->id,
        'network_type' => 'psychology',
        'industry_type' => 'biotechnology',
        'product_name' => 'Smart Bio-Sensor',
        'slug' => 'smart-bio-sensor',
        'description' => 'A cutting-edge smart bio sensor for research.',
        'product_url' => 'https://example.com/products/smart-sensor',
        'status' => 'active',
        'is_boosted' => true,
        'boost_expires_at' => now()->addDays(7),
    ]);

    $this->campaign = AdCampaign::create([
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $this->product->id,
        'user_id' => $this->user->id,
        'industry_id' => $this->industry->id,
        'boost_package_id' => $this->package->id,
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
});

test('client can batch report verified viewable impressions', function (): void {
    $response = $this->actingAs($this->viewer, 'api')
        ->postJson('/api/advertisements/impressions', [
            'campaign_ids' => [$this->campaign->id],
            'placement' => 'newsfeed',
        ]);

    $response->assertOk()
        ->assertJson([
            'success' => true,
            'recorded_count' => 1,
        ]);

    $this->assertDatabaseHas('ad_impressions', [
        'ad_campaign_id' => $this->campaign->id,
        'user_id' => $this->viewer->id,
        'placement' => 'newsfeed',
        'viewed_date' => today()->toDateString(),
    ]);

    expect($this->campaign->fresh()->total_impressions)->toBe(1)
        ->and($this->product->fresh()->impressions_count)->toBe(1);
});

test('rapid repeated impressions within debounce window are throttled to prevent spam', function (): void {
    // First impression: recorded
    $firstResponse = $this->actingAs($this->viewer, 'api')
        ->postJson('/api/advertisements/impressions', [
            'campaign_ids' => [$this->campaign->id],
            'placement' => 'industry_product_feed',
        ]);

    $firstResponse->assertOk()
        ->assertJson([
            'success' => true,
            'recorded_count' => 1,
            'debounced_count' => 0,
        ]);

    // Second impression immediately (rapid reload): debounced, does not increment total_impressions
    $secondResponse = $this->actingAs($this->viewer, 'api')
        ->postJson('/api/advertisements/impressions', [
            'campaign_ids' => [$this->campaign->id],
            'placement' => 'industry_product_feed',
        ]);

    $secondResponse->assertOk()
        ->assertJson([
            'success' => true,
            'recorded_count' => 0,
            'debounced_count' => 1,
        ]);

    // DB must still have only 1 impression record
    expect(AdImpression::where('ad_campaign_id', $this->campaign->id)->count())->toBe(1)
        ->and($this->campaign->fresh()->total_impressions)->toBe(1)
        ->and($this->product->fresh()->impressions_count)->toBe(1);
});

test('client can record ad clicks and receive product destination url', function (): void {
    $response = $this->actingAs($this->viewer, 'api')
        ->postJson("/api/advertisements/{$this->campaign->id}/click", [
            'placement' => 'newsfeed',
        ]);

    $response->assertOk()
        ->assertJson([
            'success' => true,
            'message' => 'Click recorded successfully.',
            'data' => [
                'ad_campaign_id' => $this->campaign->id,
                'total_clicks' => 1,
                'destination_url' => 'https://example.com/products/smart-sensor',
                'clicks_count' => 1,
                'views_count' => 1,
            ],
        ]);

    $this->assertDatabaseHas('ad_clicks', [
        'ad_campaign_id' => $this->campaign->id,
        'user_id' => $this->viewer->id,
        'placement' => 'newsfeed',
    ]);

    expect($this->campaign->fresh()->total_clicks)->toBe(1)
        ->and($this->product->fresh()->clicks_count)->toBe(1)
        ->and($this->product->fresh()->views_count)->toBe(1)
        ->and($this->product->fresh()->unique_views_count)->toBe(1);
});

test('click recording returns 404 for non-existent campaign', function (): void {
    $response = $this->postJson('/api/advertisements/999999/click');
    $response->assertNotFound();
});

test('rapid repeated ad clicks within debounce window are throttled to prevent spam', function (): void {
    // First click: recorded
    $firstResponse = $this->actingAs($this->viewer, 'api')
        ->postJson("/api/advertisements/{$this->campaign->id}/click", [
            'placement' => 'newsfeed',
        ]);

    $firstResponse->assertOk()
        ->assertJson([
            'success' => true,
            'debounced' => false,
        ]);

    // Second click immediately: debounced, does not increment total_clicks
    $secondResponse = $this->actingAs($this->viewer, 'api')
        ->postJson("/api/advertisements/{$this->campaign->id}/click", [
            'placement' => 'newsfeed',
        ]);

    $secondResponse->assertOk()
        ->assertJson([
            'success' => true,
            'debounced' => true,
            'data' => [
                'total_clicks' => 1,
                'clicks_count' => 1,
            ],
        ]);

    // DB must still have only 1 click record
    expect(AdClick::where('ad_campaign_id', $this->campaign->id)->count())->toBe(1)
        ->and($this->campaign->fresh()->total_clicks)->toBe(1)
        ->and($this->product->fresh()->clicks_count)->toBe(1);
});

test('industry creator or campaign owner cannot generate self impressions or clicks', function (): void {
    // Attempting impression as owner/creator:
    $impressionResponse = $this->actingAs($this->user, 'api')
        ->postJson('/api/advertisements/impressions', [
            'campaign_ids' => [$this->campaign->id],
            'placement' => 'industry_product_feed',
        ]);

    $impressionResponse->assertOk()
        ->assertJson([
            'success' => true,
            'recorded_count' => 0,
            'debounced_count' => 1,
        ]);

    expect($this->campaign->fresh()->total_impressions)->toBe(0)
        ->and($this->product->fresh()->impressions_count)->toBe(0);

    // Attempting click as owner/creator:
    $clickResponse = $this->actingAs($this->user, 'api')
        ->postJson("/api/advertisements/{$this->campaign->id}/click", [
            'placement' => 'industry_product_feed',
        ]);

    $clickResponse->assertOk()
        ->assertJson([
            'success' => true,
            'debounced' => true,
        ]);

    expect($this->campaign->fresh()->total_clicks)->toBe(0)
        ->and($this->product->fresh()->clicks_count)->toBe(0);
});

test('client can record clicks by product id, product code or slug on advertisements click route', function (): void {
    $thirdPartyViewer = User::factory()->create();
    $thirdPartyViewer->assignRole('user');
    UserProfile::create(['user_id' => $thirdPartyViewer->id]);

    // 1. Record click using product_id code on /api/advertisements/{id}/click
    $responseByCode = $this->actingAs($thirdPartyViewer, 'api')
        ->postJson("/api/advertisements/{$this->product->product_id}/click", [
            'placement' => 'industry_product_feed',
        ]);

    $responseByCode->assertOk()
        ->assertJson([
            'success' => true,
            'message' => 'Click recorded successfully.',
            'data' => [
                'ad_campaign_id' => $this->campaign->id,
                'total_clicks' => 1,
            ],
        ]);

    expect($this->campaign->fresh()->total_clicks)->toBe(1)
        ->and($this->product->fresh()->clicks_count)->toBe(1);
});

test('visiting product details route increments clicks_count and ad campaign total_clicks for boosted products', function (): void {
    $viewer = User::factory()->create();
    $viewer->assignRole('user');
    UserProfile::create(['user_id' => $viewer->id]);

    expect($this->campaign->fresh()->total_clicks)->toBe(0)
        ->and($this->product->fresh()->clicks_count)->toBe(0);

    // Visiting product details (Learn More action in feed)
    $response = $this->actingAs($viewer, 'api')
        ->getJson("/api/industry/products/{$this->product->id}/details");

    $response->assertOk()
        ->assertJsonPath('data.views_count', 1);

    expect($this->product->fresh()->clicks_count)->toBe(1)
        ->and($this->campaign->fresh()->total_clicks)->toBe(1);

    // Immediate second visit within 30-second debounce window: must not increment
    $secondResponse = $this->actingAs($viewer, 'api')
        ->getJson("/api/industry/products/{$this->product->id}/details");

    $secondResponse->assertOk();

    expect($this->product->fresh()->clicks_count)->toBe(1)
        ->and($this->campaign->fresh()->total_clicks)->toBe(1);
});

test('product creator viewing product details does not increment views or clicks', function (): void {
    expect($this->campaign->fresh()->total_clicks)->toBe(0)
        ->and($this->product->fresh()->clicks_count)->toBe(0)
        ->and($this->product->fresh()->views_count)->toBe(0);

    // Visiting product details as the product creator ($this->user)
    $response = $this->actingAs($this->user, 'api')
        ->getJson("/api/industry/products/{$this->product->id}/details");

    $response->assertOk()
        ->assertJsonPath('data.views_count', 0);

    expect($this->product->fresh()->clicks_count)->toBe(0)
        ->and($this->product->fresh()->views_count)->toBe(0)
        ->and($this->campaign->fresh()->total_clicks)->toBe(0);
});

test('the owner sees how one boost did day by day, where it was shown and what it cost', function (): void {
    $this->campaign->update(['starts_at' => now()->subDays(2)->startOfDay()->addHour(), 'amount_paid' => 10.00]);
    $guest = '203.0.113.9';

    $impression = fn (array $extra) => AdImpression::create([
        'ad_campaign_id' => $this->campaign->id,
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $this->product->id,
        ...$extra,
    ]);
    $impression(['user_id' => $this->viewer->id, 'placement' => 'newsfeed', 'viewed_date' => today()->subDays(2), 'created_at' => now()->subDays(2)]);
    $impression(['user_id' => $this->viewer->id, 'placement' => 'newsfeed', 'viewed_date' => today(), 'created_at' => now()]);
    $impression(['user_id' => null, 'ip_address' => $guest, 'placement' => 'industry_product_feed', 'viewed_date' => today(), 'created_at' => now()]);
    $impression(['user_id' => null, 'ip_address' => $guest, 'placement' => 'newsfeed', 'viewed_date' => today(), 'created_at' => now()]);
    AdClick::create([
        'ad_campaign_id' => $this->campaign->id,
        'boostable_type' => IndustryProduct::class,
        'boostable_id' => $this->product->id,
        'user_id' => $this->viewer->id,
        'placement' => 'newsfeed',
        'created_at' => now(),
    ]);

    $response = $this->actingAs($this->user, 'api')
        ->getJson("/api/industry/boost-campaigns/{$this->campaign->id}/insights");

    $response->assertOk()
        ->assertJsonPath('data.campaign.id', $this->campaign->id)
        ->assertJsonPath('data.summary.impressions', 4)
        ->assertJsonPath('data.summary.clicks', 1)
        ->assertJsonPath('data.summary.reach', 2)
        ->assertJsonPath('data.summary.ctr', 25)
        ->assertJsonPath('data.summary.cost_per_click', 10)
        ->assertJsonPath('data.summary.cost_per_thousand_impressions', 2500)
        ->assertJsonPath('data.summary.best_day', today()->toDateString());

    // Every day of the run so far, quiet days included, so the chart has no gaps.
    expect($response->json('data.daily'))->toBe([
        ['date' => today()->subDays(2)->toDateString(), 'impressions' => 1, 'clicks' => 0],
        ['date' => today()->subDay()->toDateString(), 'impressions' => 0, 'clicks' => 0],
        ['date' => today()->toDateString(), 'impressions' => 3, 'clicks' => 1],
    ]);

    expect($response->json('data.placements'))->toBe([
        ['placement' => 'newsfeed', 'label' => 'Newsfeed', 'impressions' => 3, 'clicks' => 1, 'ctr' => 33.33, 'share' => 75],
        ['placement' => 'industry_product_feed', 'label' => 'Product feed', 'impressions' => 1, 'clicks' => 0, 'ctr' => 0, 'share' => 25],
    ]);
});

test('another company cannot see the insights of a boost', function (): void {
    $this->actingAs($this->viewer, 'api')
        ->getJson("/api/industry/boost-campaigns/{$this->campaign->id}/insights")
        ->assertForbidden();

    $this->actingAs($this->user, 'api')
        ->getJson('/api/industry/boost-campaigns/999999/insights')
        ->assertNotFound();
});
