<?php

declare(strict_types=1);

use App\Models\AdCampaign;
use App\Models\ContactUs;
use App\Models\Plan;
use App\Models\Post;
use App\Models\Publication;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);
    $this->userRole = Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);

    $this->adminUser = User::factory()->create(['is_verified' => true]);
    $this->adminUser->assignRole([$this->userRole, $this->adminRole]);
    UserProfile::create(['user_id' => $this->adminUser->id]);

    $this->regularUser = User::factory()->create(['is_verified' => true]);
    $this->regularUser->assignRole($this->userRole);
    UserProfile::create(['user_id' => $this->regularUser->id]);
});

test('unauthenticated guest cannot access admin dashboard', function (): void {
    $this->getJson('/api/admin/dashboard')->assertStatus(401);
});

test('regular non-admin user cannot access admin dashboard', function (): void {
    $this->actingAs($this->regularUser, 'api')
        ->getJson('/api/admin/dashboard')
        ->assertStatus(403);
});

test('admin can retrieve dashboard composite metrics', function (): void {
    // Create test records
    Post::create([
        'user_id' => $this->adminUser->id,
        'title' => 'Test Post',
        'content' => 'Test Content',
        'visibility' => 'public',
    ]);

    Publication::create([
        'creator_id' => $this->adminUser->id,
        'title' => 'Research on Cognition',
        'slug' => 'research-on-cognition',
        'abstract' => 'Sample abstract for cognition research',
        'website_url' => 'https://example.com/publication',
        'network_type' => 'neuroscience',
        'publication_type' => 'article',
        'status' => 'active',
    ]);

    ContactUs::create([
        'name' => 'Alice Walker',
        'email' => 'alice@example.com',
        'phone' => '+123456789',
        'subject' => 'Partnership Inquiry',
        'message' => 'Hello team, interested in partnering.',
    ]);

    $plan = Plan::create([
        'name' => 'Pro Monthly',
        'billing_rate' => 300.00,
        'billing_cycle' => 'monthly',
        'features' => ['Feature A'],
    ]);

    $adCampaign = AdCampaign::create([
        'boostable_type' => Post::class,
        'boostable_id' => 1,
        'user_id' => $this->adminUser->id,
        'ad_type' => 'post',
        'amount_paid' => 100.00,
        'duration_days' => 7,
    ]);

    Transaction::create([
        'user_id' => $this->adminUser->id,
        'plan_id' => $plan->id,
        'amount' => 300.00,
        'currency' => 'usd',
        'status' => 'succeeded',
        'paid_at' => now(),
    ]);

    Transaction::create([
        'user_id' => $this->adminUser->id,
        'ad_campaign_id' => $adCampaign->id,
        'amount' => 100.00,
        'currency' => 'usd',
        'status' => 'succeeded',
        'paid_at' => now(),
    ]);

    $response = $this->actingAs($this->adminUser, 'api')
        ->getJson('/api/admin/dashboard?range=30d');

    $response->assertStatus(200)
        ->assertJsonStructure([
            'success',
            'data' => [
                'range' => ['key', 'label', 'bucket', 'from', 'to', 'previous_from', 'previous_to', 'timezone'],
                'attention' => [['key', 'label', 'count', 'detail', 'tone', 'link']],
                'kpis' => [
                    'revenue' => ['value', 'previous', 'change_pct', 'series'],
                    'mrr' => ['value', 'paying_subscriptions'],
                    'new_members' => ['value', 'previous', 'change_pct', 'series'],
                    'active_members' => ['value', 'previous', 'change_pct', 'share_pct'],
                    'paid_members' => ['value', 'total_members', 'share_pct'],
                ],
                'revenue_trend' => [['label', 'start', 'end', 'subscriptions', 'ads']],
                'member_trend' => [['label', 'start', 'end', 'new_members', 'total_members']],
                'membership' => ['total', 'basic', 'premium', 'industry', 'complimentary', 'suspended'],
                'subscriptions' => ['active', 'renewing', 'canceling', 'past_due', 'complimentary', 'started', 'ended', 'refunded'],
                'content',
                'recent_payments',
                'activity',
            ],
        ]);

    $data = $response->json('data');

    // Net revenue in the range, split by source; the trend adds up to the headline.
    expect((float) $data['kpis']['revenue']['value'])->toBe(400.0);
    expect($data['revenue_trend'])->toHaveCount(30);
    expect((float) collect($data['revenue_trend'])->sum('subscriptions'))->toBe(300.0);
    expect((float) collect($data['revenue_trend'])->sum('ads'))->toBe(100.0);

    // Admins are not members: only the regular user is counted.
    expect($data['membership']['total'])->toBe(1);
    expect($data['kpis']['new_members']['value'])->toBe(1);

    expect(collect($data['attention'])->pluck('key')->all())
        ->toBe(['open_reports', 'appeals', 'past_due', 'deletion_requests', 'unread_messages', 'incomplete_signups']);
    expect(collect($data['attention'])->firstWhere('key', 'unread_messages')['count'])->toBe(1);

    expect($data['recent_payments'])->toHaveCount(2);
    expect($data['activity'])->not->toBeEmpty();
});

test('dashboard ranges bucket the charts by day, week or month', function (string $range, int $points): void {
    $this->actingAs($this->adminUser, 'api')
        ->getJson('/api/admin/dashboard?range='.$range)
        ->assertOk()
        ->assertJsonCount($points, 'data.revenue_trend')
        ->assertJsonCount($points, 'data.member_trend');
})->with([
    'week' => ['7d', 7],
    'month' => ['30d', 30],
    'quarter' => ['90d', 13],
    'year' => ['12m', 12],
]);

test('dashboard rejects an unknown range', function (): void {
    $this->actingAs($this->adminUser, 'api')
        ->getJson('/api/admin/dashboard?range=forever')
        ->assertStatus(422);
});
