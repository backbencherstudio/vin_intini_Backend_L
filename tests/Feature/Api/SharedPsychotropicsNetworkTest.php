<?php

namespace Tests\Feature\Api;

use App\Enums\AdCampaignStatus;
use App\Enums\PlanType;
use App\Models\AdCampaign;
use App\Models\Industry;
use App\Models\IndustryCategory;
use App\Models\IndustryProduct;
use App\Models\IndustrySections;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserProfile;
use App\Services\Industry\SharedIndustryNetworks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Psychotropics are listed once and shown on both networks (config/industry.php).
 */
class SharedPsychotropicsNetworkTest extends TestCase
{
    use RefreshDatabase;

    private User $creator;

    private Industry $industry;

    private IndustrySections $psychSection;

    private IndustryCategory $psychCategory;

    private IndustrySections $neuroSection;

    private IndustrySections $neuroBiotech;

    private IndustryCategory $neuroBiotechCategory;

    private IndustrySections $psychBiotech;

    private IndustryCategory $psychBiotechCategory;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);

        $this->creator = User::factory()->create();
        $this->creator->assignRole('user');
        UserProfile::create(['user_id' => $this->creator->id]);

        $this->industry = Industry::create([
            'created_by' => $this->creator->id,
            'name' => 'Pharma Co',
            'slug' => 'pharma-co',
            'industry' => 'psychotropics',
            'status' => 'approved',
        ]);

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

        $this->psychSection = IndustrySections::create([
            'name' => 'Psychotropic Medications',
            'network_type' => 'psychology',
            'industry_type' => 'psychotropics',
            'is_active' => true,
        ]);
        $this->psychCategory = IndustryCategory::create([
            'section_id' => $this->psychSection->id,
            'category_name' => 'Antidepressants',
        ]);

        // The neuroscience copy stays in the database, unused while shared.
        $this->neuroSection = IndustrySections::create([
            'name' => 'Psychotropic Medications',
            'network_type' => 'neuroscience',
            'industry_type' => 'psychotropics',
            'is_active' => true,
        ]);
        IndustryCategory::create([
            'section_id' => $this->neuroSection->id,
            'category_name' => 'Antidepressants',
        ]);

        $this->neuroBiotech = IndustrySections::create([
            'name' => 'Neuro Equipment',
            'network_type' => 'neuroscience',
            'industry_type' => 'biotechnology',
            'is_active' => true,
        ]);
        $this->neuroBiotechCategory = IndustryCategory::create([
            'section_id' => $this->neuroBiotech->id,
            'category_name' => 'Scanners',
        ]);

        $this->psychBiotech = IndustrySections::create([
            'name' => 'Psych Equipment',
            'network_type' => 'psychology',
            'industry_type' => 'biotechnology',
            'is_active' => true,
        ]);
        $this->psychBiotechCategory = IndustryCategory::create([
            'section_id' => $this->psychBiotech->id,
            'category_name' => 'Scanners',
        ]);
    }

    private function product(string $network, string $industry, int $sectionId, int $categoryId, string $name): IndustryProduct
    {
        return IndustryProduct::create([
            'creator_id' => $this->creator->id,
            'industry_id' => $this->industry->id,
            'network_type' => $network,
            'industry_type' => $industry,
            'section_id' => $sectionId,
            'category_id' => $categoryId,
            'product_name' => $name,
            'slug' => str($name)->slug().'-'.uniqid(),
            'description' => 'Description',
            'information_confirmed' => true,
            'status' => 'active',
        ]);
    }

    public function test_psychotropics_product_created_for_neuroscience_is_stored_once_under_psychology(): void
    {
        $response = $this->actingAs($this->creator, 'api')
            ->postJson('/api/industry/products/create', [
                'product_name' => 'Calmex',
                'network_type' => 'neuroscience',
                'industry_type' => 'psychotropics',
                'section_id' => $this->psychSection->id,
                'category_id' => $this->psychCategory->id,
                'description' => 'An antidepressant.',
                'image' => UploadedFile::fake()->image('calmex.jpg'),
                'information_confirmed' => true,
            ]);

        $response->assertCreated();
        $this->assertDatabaseHas('industry_products', [
            'product_name' => 'Calmex',
            'network_type' => 'psychology',
            'section_id' => $this->psychSection->id,
        ]);
        $this->assertSame(1, IndustryProduct::where('product_name', 'Calmex')->count());
    }

    public function test_both_network_feeds_show_the_same_psychotropics_products(): void
    {
        $product = $this->product('psychology', 'psychotropics', $this->psychSection->id, $this->psychCategory->id, 'Calmex');

        foreach (['psychology', 'neuroscience'] as $network) {
            $overview = $this->actingAs($this->creator, 'api')
                ->getJson("/api/industry/product-feed?network_type={$network}&industry_type=psychotropics");
            $overview->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.section_id', $this->psychSection->id)
                ->assertJsonPath('data.0.network_type', $network)
                ->assertJsonPath('data.0.products.0.id', $product->id)
                ->assertJsonPath('data.0.products.0.network_label', 'Psychology & Neuroscience')
                ->assertJsonPath('data.0.products.0.shared_across_networks', true);

            $section = $this->actingAs($this->creator, 'api')
                ->getJson("/api/industry/product-feed?network_type={$network}&industry_type=psychotropics&section_id={$this->psychSection->id}");
            $section->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $product->id);
        }
    }

    public function test_intake_sections_for_neuroscience_psychotropics_are_the_shared_ones(): void
    {
        $this->actingAs($this->creator, 'api')
            ->getJson('/api/industry/products/sections?network_type=neuroscience&industry_type=psychotropics')
            ->assertOk()
            ->assertJsonPath('shared_across_networks', true)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->psychSection->id);

        $ids = collect($this->actingAs($this->creator, 'api')
            ->getJson('/api/industry/products/sections?network_type=neuroscience')
            ->assertOk()
            ->assertJsonPath('shared_across_networks', false)
            ->json('data'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$this->psychSection->id, $this->neuroBiotech->id], $ids);
        $this->assertNotContains($this->psychBiotech->id, $ids);
    }

    public function test_biotechnology_stays_split_by_network(): void
    {
        $this->product('psychology', 'biotechnology', $this->psychBiotech->id, $this->psychBiotechCategory->id, 'Psych Scanner');
        $neuro = $this->product('neuroscience', 'biotechnology', $this->neuroBiotech->id, $this->neuroBiotechCategory->id, 'Neuro Scanner');

        $this->actingAs($this->creator, 'api')
            ->getJson("/api/industry/product-feed?network_type=neuroscience&industry_type=biotechnology&section_id={$this->neuroBiotech->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $neuro->id);

        $this->actingAs($this->creator, 'api')
            ->getJson('/api/industry/products/sections?network_type=neuroscience&industry_type=biotechnology')
            ->assertJsonPath('shared_across_networks', false)
            ->assertJsonCount(1, 'data');
    }

    public function test_my_listings_on_neuroscience_include_shared_products(): void
    {
        $this->product('psychology', 'psychotropics', $this->psychSection->id, $this->psychCategory->id, 'Calmex');
        $this->product('psychology', 'biotechnology', $this->psychBiotech->id, $this->psychBiotechCategory->id, 'Psych Scanner');

        $names = collect($this->actingAs($this->creator, 'api')
            ->getJson('/api/industry/products/my-listings?network_type=neuroscience')
            ->assertOk()
            ->json('data'))->pluck('product_name')->all();

        $this->assertContains('Calmex', $names);
        $this->assertNotContains('Psych Scanner', $names);
    }

    public function test_campaign_network_is_both_for_shared_products(): void
    {
        $shared = $this->product('psychology', 'psychotropics', $this->psychSection->id, $this->psychCategory->id, 'Calmex');
        $split = $this->product('neuroscience', 'biotechnology', $this->neuroBiotech->id, $this->neuroBiotechCategory->id, 'Neuro Scanner');

        $this->assertSame('both', SharedIndustryNetworks::campaignNetwork($shared));
        $this->assertSame('neuroscience', SharedIndustryNetworks::campaignNetwork($split));
    }

    public function test_removing_the_industry_from_config_splits_it_again(): void
    {
        config(['industry.shared_across_networks' => []]);
        $this->product('psychology', 'psychotropics', $this->psychSection->id, $this->psychCategory->id, 'Calmex');

        $this->actingAs($this->creator, 'api')
            ->getJson('/api/industry/products/sections?network_type=neuroscience&industry_type=psychotropics')
            ->assertJsonPath('shared_across_networks', false)
            ->assertJsonPath('data.0.id', $this->neuroSection->id);

        $this->actingAs($this->creator, 'api')
            ->getJson("/api/industry/product-feed?network_type=neuroscience&industry_type=psychotropics&section_id={$this->neuroSection->id}")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_merge_command_moves_neuroscience_products_with_a_backup_and_restores_them(): void
    {
        Storage::fake('local');
        $neuroCategory = IndustryCategory::where('section_id', $this->neuroSection->id)->firstOrFail();
        $moved = $this->product('neuroscience', 'psychotropics', $this->neuroSection->id, $neuroCategory->id, 'Old Neuro Drug');
        $biotech = $this->product('neuroscience', 'biotechnology', $this->neuroBiotech->id, $this->neuroBiotechCategory->id, 'Neuro Scanner');
        $campaign = AdCampaign::create([
            'boostable_type' => IndustryProduct::class,
            'boostable_id' => $moved->id,
            'user_id' => $this->creator->id,
            'industry_id' => $this->industry->id,
            'ad_type' => 'product',
            'network_type' => 'neuroscience',
            'placements' => ['marketplace'],
            'amount_paid' => 10,
            'duration_days' => 7,
            'starts_at' => now(),
            'ends_at' => now()->addDays(7),
            'status' => AdCampaignStatus::ACTIVE,
        ]);

        $this->artisan('industry:merge-shared-networks --dry-run')->assertSuccessful();
        $this->assertSame('neuroscience', $moved->fresh()->network_type);

        $this->artisan('industry:merge-shared-networks')->assertSuccessful();

        $after = $moved->fresh();
        $this->assertSame('psychology', $after->network_type);
        $this->assertSame($this->psychSection->id, (int) $after->section_id);
        $this->assertSame($this->psychCategory->id, (int) $after->category_id);
        $this->assertSame('both', $campaign->fresh()->network_type);
        $this->assertSame('neuroscience', $biotech->fresh()->network_type);

        $backups = Storage::disk('local')->files('industry-network-merge');
        $this->assertCount(1, $backups);

        $this->artisan('industry:merge-shared-networks --restore='.$backups[0])->assertSuccessful();

        $restored = $moved->fresh();
        $this->assertSame('neuroscience', $restored->network_type);
        $this->assertSame($this->neuroSection->id, (int) $restored->section_id);
        $this->assertSame($neuroCategory->id, (int) $restored->category_id);
        $this->assertSame('neuroscience', $campaign->fresh()->network_type);
    }

    public function test_shared_product_campaign_counts_impressions_and_lists_on_both_networks(): void
    {
        $product = $this->product('psychology', 'psychotropics', $this->psychSection->id, $this->psychCategory->id, 'Calmex');
        $campaign = AdCampaign::create([
            'boostable_type' => IndustryProduct::class,
            'boostable_id' => $product->id,
            'user_id' => $this->creator->id,
            'industry_id' => $this->industry->id,
            'ad_type' => 'product',
            'network_type' => SharedIndustryNetworks::campaignNetwork($product),
            'placements' => ['marketplace'],
            'amount_paid' => 10,
            'duration_days' => 7,
            'starts_at' => now(),
            'ends_at' => now()->addDays(7),
            'status' => AdCampaignStatus::ACTIVE,
        ]);

        foreach (['psychology', 'neuroscience'] as $network) {
            $ids = collect($this->actingAs($this->creator, 'api')
                ->getJson("/api/industry/boost-campaigns?network_type={$network}")
                ->assertOk()
                ->json('data.campaigns.data'))->pluck('id')->all();
            $this->assertContains($campaign->id, $ids, "missing on {$network}");
        }

        // Two different viewers, one on each network page: both impressions count on the one campaign.
        foreach (['psychology', 'neuroscience'] as $i => $network) {
            $viewer = User::factory()->create();
            $viewer->assignRole('user');
            UserProfile::create(['user_id' => $viewer->id]);
            $this->actingAs($viewer, 'api')
                ->postJson('/api/advertisements/impressions', ['campaign_ids' => [$campaign->id], 'placement' => 'marketplace'])
                ->assertOk()
                ->assertJsonPath('recorded_count', 1);
        }

        $this->assertSame(2, $campaign->fresh()->total_impressions);
        $this->assertSame(2, (int) $product->fresh()->impressions_count);
    }

    public function test_admin_creates_psychotropics_from_the_neuroscience_page_and_it_is_shared(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);
        $admin = User::factory()->create(['is_verified' => true]);
        $admin->assignRole('admin');

        $owner = User::factory()->create(['is_verified' => true, 'is_suspended' => false]);
        $company = Industry::create([
            'name' => 'Verified Pharma',
            'slug' => 'verified-pharma',
            'industry' => 'psychotropics',
            'status' => 'active',
            'authorization_confirmed' => true,
            'authorization_confirmed_at' => now(),
            'created_by' => $owner->id,
        ]);

        // The admin Neuroscience → Psychotropics page lists the shared (psychology) sections.
        $sectionIds = collect($this->actingAs($admin, 'api')
            ->getJson('/api/admin/products?network_type=neuroscience&industry_type=psychotropics')
            ->assertOk()
            ->json('data.sections'))->pluck('id')->all();
        $this->assertSame([$this->psychSection->id], $sectionIds);

        $this->actingAs($admin, 'api')
            ->post('/api/admin/products/create', [
                'industry_id' => $company->id,
                'product_name' => 'Admin Calmex',
                'network_type' => 'neuroscience',
                'industry_type' => 'psychotropics',
                'section_id' => $this->psychSection->id,
                'category_id' => $this->psychCategory->id,
                'description' => 'Added by an admin.',
                'image' => UploadedFile::fake()->image('admin.jpg'),
            ], ['Accept' => 'application/json'])
            ->assertCreated();

        $product = IndustryProduct::where('product_name', 'Admin Calmex')->firstOrFail();
        $this->assertSame('psychology', $product->network_type);

        foreach (['psychology', 'neuroscience'] as $network) {
            $ids = collect($this->actingAs($this->creator, 'api')
                ->getJson("/api/industry/product-feed?network_type={$network}&industry_type=psychotropics&section_id={$this->psychSection->id}")
                ->assertOk()
                ->json('data'))->pluck('id')->all();
            $this->assertContains($product->id, $ids, "missing on {$network}");
        }
    }
}
