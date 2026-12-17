<?php

declare(strict_types=1);

use App\Models\AcademiaFacility;
use App\Models\AcademiaJob;
use App\Models\AcademiaPostBaccalaureateCategory;
use App\Models\AcademiaPostBaccalaureateProgram;
use App\Models\AcademiaUniversity;
use App\Models\State;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->admin = User::factory()->create(['is_verified' => true]);
    $this->admin->assignRole(Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']));
    $this->state = State::create(['name' => 'Missouri', 'code' => 'MO', 'slug' => 'missouri']);
});

dataset('academia records', [
    'university' => fn (): string => '/api/admin/academia/university/update/'.AcademiaUniversity::create([
        'state_id' => State::first()->id,
        'name' => 'University of Missouri',
    ])->id,
    'facility' => fn (): string => '/api/admin/academia/facility/update/'.AcademiaFacility::create([
        'state_id' => State::first()->id,
        'name' => 'Columbia VA',
        'type' => 'va_facility',
    ])->id,
    'job' => fn (): string => '/api/admin/academia/job/update/'.AcademiaJob::create([
        'state_id' => State::first()->id,
        'title' => 'Psychologist',
        'company_name' => 'Columbia Clinic',
        'category' => 'private_practice',
    ])->id,
]);

test('map coordinates with a trailing comma or out of range are rejected', function (string $url): void {
    $this->actingAs($this->admin, 'api')
        ->putJson($url, ['latitude' => '38.93835123828348,', 'longitude' => '-92.3285'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['latitude']);

    $this->actingAs($this->admin, 'api')
        ->putJson($url, ['latitude' => 95, 'longitude' => 200])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['latitude', 'longitude']);
})->with('academia records');

test('valid map coordinates are accepted', function (string $url): void {
    $this->actingAs($this->admin, 'api')
        ->putJson($url, ['latitude' => 38.9383, 'longitude' => -92.3285])
        ->assertOk();
})->with('academia records');

test('long coordinates are rounded to fit the column instead of failing', function (string $url): void {
    $this->actingAs($this->admin, 'api')
        ->putJson($url, ['latitude' => '38.9383512382834812345', 'longitude' => '-92.3285965288362112345'])
        ->assertOk();
})->with('academia records');

test('coordinates can never be left empty', function (string $url): void {
    // Creating without them, or with only one, is refused.
    $this->actingAs($this->admin, 'api')
        ->postJson('/api/admin/academia/university/create', ['name' => 'Truman State', 'state_id' => $this->state->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['latitude', 'longitude']);

    $this->actingAs($this->admin, 'api')
        ->postJson('/api/admin/academia/university/create', ['name' => 'Truman State', 'state_id' => $this->state->id, 'latitude' => 40.1874])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['longitude']);

    // Clearing them on an update is refused too.
    $this->actingAs($this->admin, 'api')
        ->putJson($url, ['latitude' => '', 'longitude' => null])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['latitude', 'longitude']);
})->with('academia records');

test('post-baccalaureate programs need coordinates too', function (): void {
    $category = AcademiaPostBaccalaureateCategory::create(['name' => 'Post-Bacc Program', 'is_active' => true]);

    $this->actingAs($this->admin, 'api')
        ->postJson('/api/admin/academia/post-baccalaureate/create', [
            'program_name' => 'MU Post-Bacc', 'state_id' => $this->state->id, 'category_ids' => [$category->id],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['latitude', 'longitude']);
});

test('a website without a scheme gets https and non-urls are rejected', function (): void {
    $this->actingAs($this->admin, 'api')
        ->postJson('/api/admin/academia/facility/create', [
            'name' => 'Columbia VA', 'state_id' => $this->state->id, 'type' => 'va_facility', 'website' => 'va.gov/columbia',
            'latitude' => 38.9364, 'longitude' => -92.3343,
        ])
        ->assertCreated();
    expect(AcademiaFacility::where('name', 'Columbia VA')->value('website'))->toBe('https://va.gov/columbia');

    $this->actingAs($this->admin, 'api')
        ->postJson('/api/admin/academia/residency/create', [
            'program_name' => 'MU Neurology', 'state_id' => $this->state->id, 'degree_types' => ['Residency'], 'website' => 'not a website',
            'latitude' => 38.9384, 'longitude' => -92.3286,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['website']);
});

test('long post-baccalaureate coordinates are rounded too', function (): void {
    $category = AcademiaPostBaccalaureateCategory::create(['name' => 'Post-Bacc Program', 'is_active' => true]);

    $this->actingAs($this->admin, 'api')
        ->postJson('/api/admin/academia/post-baccalaureate/create', [
            'program_name' => 'MU Post-Bacc', 'state_id' => $this->state->id, 'category_ids' => [$category->id],
            'latitude' => '38.9383512382834812345', 'longitude' => '-92.3285965288362112345',
        ])
        ->assertCreated();

    expect(AcademiaPostBaccalaureateProgram::where('program_name', 'MU Post-Bacc')->value('latitude'))->toBe('38.93835124');
});
