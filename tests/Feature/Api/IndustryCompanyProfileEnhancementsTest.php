<?php

namespace Tests\Feature\Api;

use App\Models\Education;
use App\Models\Industry;
use App\Models\Institution;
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

class IndustryCompanyProfileEnhancementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_company_creation_and_update_support_publications_industry(): void
    {
        $owner = $this->makeCompletedCompanyOwner();

        $createRes = $this->actingAs($owner, 'api')->postJson('/api/industry/create', [
            'name' => 'Mind Journal Press',
            'tagline' => 'A biotech company creating products to support brain health',
            'address' => '100 Main St',
            'website' => 'https://yourcompany.com',
            'industry' => 'publications',
            'company_size' => '10 - 100',
            'description' => 'Publishing neuro research',
            'authorization_confirmed' => true,
        ]);

        $createRes
            ->assertCreated()
            ->assertJsonPath('data.industry', 'publications');

        $companyId = $createRes->json('data.id');

        $this->actingAs($owner, 'api')->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('industry.company.industry', 'publications');

        $this->actingAs($owner, 'api')->getJson("/api/industry/show/{$companyId}")
            ->assertOk()
            ->assertJsonPath('data.industry', 'publications');

        $this->actingAs($owner, 'api')->postJson('/api/industry/update', [
            'industry' => 'biotechnology',
        ])
            ->assertOk()
            ->assertJsonPath('data.industry', 'biotechnology');
    }

    public function test_company_logo_and_cover_are_scaled_down_and_saved_as_webp(): void
    {
        Storage::fake('public');
        $owner = $this->makeCompletedCompanyOwner();

        $this->actingAs($owner, 'api')->postJson('/api/industry/create', [
            'name' => 'Webp Labs',
            'industry' => 'biotechnology',
            'authorization_confirmed' => true,
            'logo' => UploadedFile::fake()->image('logo.png', 600, 600),
            'cover_image' => UploadedFile::fake()->image('cover.jpg', 2400, 800),
        ])->assertCreated();

        $industry = Industry::where('created_by', $owner->id)->firstOrFail();
        $logo = $industry->getRawOriginal('logo');
        $cover = $industry->getRawOriginal('cover_image');

        $this->assertStringStartsWith('industries/logos/', $logo);
        $this->assertStringEndsWith('.webp', $logo);
        $this->assertStringEndsWith('.webp', $cover);
        Storage::disk('public')->assertExists([$logo, $cover]);
        // Wider than 1920px is scaled down.
        $this->assertSame(1920, getimagesize(Storage::disk('public')->path($cover))[0]);

        // A new logo on update is optimized too, and the old file is removed.
        $this->actingAs($owner, 'api')->postJson('/api/industry/update', [
            'logo' => UploadedFile::fake()->image('new-logo.jpg', 300, 300),
        ])->assertOk();

        $newLogo = $industry->fresh()->getRawOriginal('logo');
        $this->assertStringEndsWith('.webp', $newLogo);
        Storage::disk('public')->assertExists($newLogo);
        Storage::disk('public')->assertMissing($logo);
    }

    private function makeCompletedCompanyOwner(): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::firstOrCreate([
            'name' => 'user',
            'guard_name' => 'api',
        ]);

        $user = User::factory()->create([
            'is_verified' => true,
            'first_name' => 'Vin',
            'last_name' => 'Tester',
            'title' => 'Founder',
            'profile_image' => 'profile_photos/test.jpg',
        ]);

        $user->assignRole($role);

        UserProfile::create([
            'user_id' => $user->id,
            'interests' => ['Neuroscience'],
            'about' => 'Test bio',
            'setup_education_completed' => true,
            'setup_alerts_completed' => true,
        ]);

        $institution = Institution::firstOrCreate(
            ['name' => 'Test University'],
            ['type' => 'University', 'country' => 'USA', 'is_verified' => true],
        );

        Education::create([
            'user_id' => $user->id,
            'institution_id' => $institution->id,
            'degree' => "Bachelor's Degree",
            'field_study' => 'Neuroscience',
            'start_month' => 'January',
            'start_year' => '2020',
            'is_current' => true,
        ]);

        $plan = Plan::create([
            'name' => 'Company Plan',
            'billing_rate' => 10,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'features' => ['company_profile'],
        ]);

        Subscription::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'platform' => 'stripe',
            'provider_subscription_id' => 'sub_'.$user->id,
            'provider_customer_id' => (string) $user->id,
            'product_id' => 'prod_company',
            'status' => 'active',
            'current_period_end' => now()->addMonth(),
        ]);

        return $user;
    }
}
