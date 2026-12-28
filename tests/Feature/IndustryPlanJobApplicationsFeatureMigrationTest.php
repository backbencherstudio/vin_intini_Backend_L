<?php

declare(strict_types=1);

use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('the migration lists job applications on industry plans only, once, and can be undone', function (): void {
    $industry = Plan::create([
        'name' => 'Industry Pro', 'plan_type' => 'industry', 'status' => 'active',
        'billing_rate' => 19.99, 'billing_cycle' => 'monthly',
        'features' => ['company_profile', 'job_applications_received'],
    ]);
    $premium = Plan::create([
        'name' => 'Premium', 'plan_type' => 'premium', 'status' => 'active',
        'billing_rate' => 4.99, 'billing_cycle' => 'monthly',
        'features' => ['direct_messaging'],
    ]);

    $migration = require database_path('migrations/2026_12_28_100000_add_job_applications_feature_to_industry_plans.php');

    $migration->up();
    $migration->up();

    expect($industry->fresh()->features)->toBe(['company_profile', 'job_applications_received', 'job_applications'])
        ->and($premium->fresh()->features)->toBe(['direct_messaging']);

    $this->getJson('/api/public/plans')->assertOk();

    $migration->down();

    expect($industry->fresh()->features)->toBe(['company_profile', 'job_applications_received'])
        ->and($premium->fresh()->features)->toBe(['direct_messaging']);
});
