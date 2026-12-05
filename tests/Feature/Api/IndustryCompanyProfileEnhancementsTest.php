<?php

namespace Tests\Feature\Api;

use App\Models\Education;
use App\Models\Institution;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
