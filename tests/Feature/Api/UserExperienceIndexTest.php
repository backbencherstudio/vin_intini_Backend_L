<?php

namespace Tests\Feature\Api;

use App\Models\Company;
use App\Models\Experience;
use App\Models\User;
use App\Models\UserProfile;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class UserExperienceIndexTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_duration_with_part_of_a_month_raises_no_deprecation(): void
    {
        // Carbon 3 returns months as a float (13.47 here); intdiv() on it is deprecated.
        $this->withoutDeprecationHandling();
        Carbon::setTestNow(Carbon::parse('2026-04-15 12:00:00'));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user = User::factory()->create();
        $user->assignRole(Role::create(['name' => 'user', 'guard_name' => 'api']));
        UserProfile::create(['user_id' => $user->id]);

        Experience::factory()->create([
            'user_id' => $user->id,
            'company_id' => Company::factory()->create()->id,
            'start_date' => Carbon::parse('2025-03-01'),
            'end_date' => null,
            'is_current' => true,
        ]);

        $this->actingAs($user, 'api')->getJson('/api/experience/list')
            ->assertOk()
            ->assertJsonPath('data.0.experiences.0.duration', '1 year 1 month');
    }

    public function test_user_experiences_are_grouped_by_company(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-04-12 00:00:00'));

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::create([
            'name' => 'user',
            'guard_name' => 'api',
        ]);

        $user = User::factory()->create();
        $user->assignRole($role);

        UserProfile::create(['user_id' => $user->id]);

        $oldCompany = Company::factory()->create();
        $newCompany = Company::factory()->create();

        Experience::factory()->create([
            'user_id' => $user->id,
            'company_id' => $oldCompany->id,
            'title' => 'UI Designer',
            'employment_type' => 'Full-time',
            'start_date' => Carbon::parse('2023-03-01'),
            'end_date' => Carbon::parse('2024-03-01'),
            'is_current' => false,
        ]);

        Experience::factory()->create([
            'user_id' => $user->id,
            'company_id' => $newCompany->id,
            'title' => 'Web Developer',
            'employment_type' => 'Full-time',
            'start_date' => Carbon::parse('2025-03-01'),
            'end_date' => null,
            'is_current' => true,
        ]);

        Experience::factory()->create([
            'user_id' => $user->id,
            'company_id' => $oldCompany->id,
            'employment_type' => 'Part-time',
            'start_date' => Carbon::parse('2022-03-01'),
            'end_date' => Carbon::parse('2022-09-01'),
            'is_current' => false,
        ]);

        $response = $this->actingAs($user, 'api')->getJson('/api/experience/list');

        $response
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.company.id', $newCompany->id)
            ->assertJsonPath('data.1.company.id', $oldCompany->id)
            ->assertJsonPath('data.0.company_name', $newCompany->name)
            ->assertJsonPath('data.1.company_name', $oldCompany->name)
            ->assertJsonPath('data.0.job_type', 'Full-time')
            ->assertJsonPath('data.0.period', '1 year 1 month')
            ->assertJsonPath('data.0.summary', 'Full-time • 1 year 1 month')
            ->assertJsonCount(1, 'data.0.experiences')
            ->assertJsonCount(2, 'data.1.experiences')
            ->assertJsonMissingPath('data.0.experiences.0.company')
            ->assertJsonMissingPath('data.1.experiences.0.company')

            ->assertJsonPath('data.0.experiences.0.company_id', $newCompany->id)
            ->assertJsonPath('data.0.experiences.0.company_name', $newCompany->name)
            ->assertJsonPath('data.0.experiences.0.experience_title', 'Web Developer')
            ->assertJsonPath('data.0.experiences.0.start_date', 'Mar 2025')
            ->assertJsonPath('data.0.experiences.0.starting_date', 'Mar 2025')
            ->assertJsonPath('data.0.experiences.0.end_date', 'Present')
            ->assertJsonPath('data.0.experiences.0.ending_date', 'Present')
            ->assertJsonPath('data.0.experiences.0.status', 'Present')
            ->assertJsonPath('data.0.experiences.0.status_label', 'Still working')
            ->assertJsonPath('data.0.experiences.0.duration', '1 year 1 month')
            ->assertJsonPath('data.0.experiences.0.total_time', '1 year 1 month')
            ->assertJsonPath('data.0.experiences.0.timeline', 'Mar 2025 • Still working • 1 year 1 month')

            ->assertJsonPath('data.1.experiences.0.company_id', $oldCompany->id)
            ->assertJsonPath('data.1.experiences.0.company_name', $oldCompany->name)
            ->assertJsonPath('data.1.experiences.0.experience_title', 'UI Designer')
            ->assertJsonPath('data.1.experiences.0.start_date', 'Mar 2023')
            ->assertJsonPath('data.1.experiences.0.end_date', 'Mar 2024')
            ->assertJsonPath('data.1.experiences.0.status', 'Ended')
            ->assertJsonPath('data.1.experiences.0.status_label', 'Completed')
            ->assertJsonPath('data.1.experiences.0.duration', '1 year');

        Carbon::setTestNow();
    }
}
