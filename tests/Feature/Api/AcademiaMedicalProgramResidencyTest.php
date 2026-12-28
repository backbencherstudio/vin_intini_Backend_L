<?php

declare(strict_types=1);

use App\Models\AcademiaMedicalResidency;
use App\Models\State;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function makeResidencyActor(string $roleName): User
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $role = Role::firstOrCreate([
        'name' => $roleName,
        'guard_name' => 'api',
    ]);

    $user = User::factory()->create([
        'is_verified' => true,
    ]);
    $user->assignRole($role);

    if ($roleName === 'user') {
        UserProfile::create([
            'user_id' => $user->id,
            'country' => 'United States',
        ]);
    }

    return $user;
}

test('migrations rename MD-DO and Residencies to Residency without touching other categories or duplicating', function (): void {
    $state = State::create(['name' => 'North Carolina', 'code' => 'NC', 'slug' => 'north-carolina']);

    $legacyMdDo = AcademiaMedicalResidency::create([
        'state_id' => $state->id,
        'program_name' => 'Wake Forest Psychiatry Residency',
        'location' => 'Winston-Salem',
        'degree_types' => ['MD-DO'],
    ]);

    $legacyPlural = AcademiaMedicalResidency::create([
        'state_id' => $state->id,
        'program_name' => 'Duke Psychiatry Residency',
        'location' => 'Durham',
        'degree_types' => ['Residencies'],
    ]);

    $mixed = AcademiaMedicalResidency::create([
        'state_id' => $state->id,
        'program_name' => 'Mixed Program',
        'location' => 'Durham',
        'degree_types' => ['MD-DO', 'Residencies', 'Residency', 'MD'],
    ]);

    $mdPhd = AcademiaMedicalResidency::create([
        'state_id' => $state->id,
        'program_name' => 'UNC MD-PhD Program',
        'location' => 'Chapel Hill',
        'degree_types' => ['MD-PhD'],
    ]);

    $doProgram = AcademiaMedicalResidency::create([
        'state_id' => $state->id,
        'program_name' => 'Campbell DO Program',
        'location' => 'Buies Creek',
        'degree_types' => ['DO'],
    ]);

    $migration1 = require database_path('migrations/2026_12_08_100000_rename_md_do_to_residencies_in_academia_medical_residencies_table.php');
    $migration2 = require database_path('migrations/2026_12_08_110000_rename_residencies_to_residency_in_academia_medical_residencies_table.php');

    $migration1->up();
    $migration2->up();
    // Run twice to confirm idempotency
    $migration2->up();

    expect($legacyMdDo->fresh()->degree_types)->toBe(['Residency']);
    expect($legacyPlural->fresh()->degree_types)->toBe(['Residency']);
    expect($mixed->fresh()->degree_types)->toBe(['Residency', 'MD']);
    expect($mdPhd->fresh()->degree_types)->toBe(['MD-PhD']);
    expect($doProgram->fresh()->degree_types)->toBe(['DO']);
});

test('public residencies endpoint supports All, MD-PhD, MD, DO, and Residency filters including legacy fallbacks', function (): void {
    $user = makeResidencyActor('user');
    $state = State::create(['name' => 'North Carolina', 'code' => 'NC', 'slug' => 'north-carolina']);

    AcademiaMedicalResidency::create([
        'state_id' => $state->id,
        'program_name' => 'Duke Psychiatry Residency',
        'location' => 'Durham',
        'degree_types' => ['Residency'],
    ]);

    AcademiaMedicalResidency::create([
        'state_id' => $state->id,
        'program_name' => 'Legacy Plural Residency',
        'location' => 'Greensboro',
        'degree_types' => ['Residencies'],
    ]);

    AcademiaMedicalResidency::create([
        'state_id' => $state->id,
        'program_name' => 'Legacy Unmigrated Residency',
        'location' => 'Asheville',
        'degree_types' => ['MD-DO'],
    ]);

    AcademiaMedicalResidency::create([
        'state_id' => $state->id,
        'program_name' => 'UNC School of Medicine MD-PhD',
        'location' => 'Chapel Hill',
        'degree_types' => ['MD-PhD'],
    ]);

    AcademiaMedicalResidency::create([
        'state_id' => $state->id,
        'program_name' => 'Wake Forest School of Medicine MD',
        'location' => 'Winston-Salem',
        'degree_types' => ['MD'],
    ]);

    AcademiaMedicalResidency::create([
        'state_id' => $state->id,
        'program_name' => 'Campbell University SOM DO',
        'location' => 'Buies Creek',
        'degree_types' => ['DO'],
    ]);

    $this->actingAs($user, 'api')
        ->getJson('/api/states/NC/residencies')
        ->assertOk()
        ->assertJsonPath('total', 6);

    $residencyResponse = $this->actingAs($user, 'api')
        ->getJson('/api/states/NC/residencies?degree=Residency')
        ->assertOk()
        ->assertJsonPath('total', 3);

    $returnedNames = collect($residencyResponse->json('data'))->pluck('program_name')->all();
    expect($returnedNames)->toContain(
        'Duke Psychiatry Residency',
        'Legacy Plural Residency',
        'Legacy Unmigrated Residency'
    );

    $legacyDegrees = collect($residencyResponse->json('data'))
        ->firstWhere('program_name', 'Legacy Unmigrated Residency')['degree_types'];
    expect($legacyDegrees)->toBe(['Residency']);

    $this->actingAs($user, 'api')
        ->getJson('/api/states/NC/residencies?degree=MD')
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.program_name', 'Wake Forest School of Medicine MD');

    $this->actingAs($user, 'api')
        ->getJson('/api/states/NC/residencies?degree=DO')
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.program_name', 'Campbell University SOM DO');

    $this->actingAs($user, 'api')
        ->getJson('/api/states/NC/residencies?degree=MD-PhD')
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.program_name', 'UNC School of Medicine MD-PhD');
});

test('admin can filter, create, and update medical programs and residencies with category validation', function (): void {
    $admin = makeResidencyActor('admin');
    $state = State::create(['name' => 'North Carolina', 'code' => 'NC', 'slug' => 'north-carolina']);

    // Reject unknown free-text categories
    $this->actingAs($admin, 'api')
        ->postJson('/api/admin/academia/residency/create', [
            'program_name' => 'Invalid Category Program',
            'state_id' => $state->id,
            'latitude' => 35.6127,
            'longitude' => -77.3664,
            'degree_types' => 'sdfsdf',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['degree_types']);

    // Create with array of allowed categories (including legacy MD-DO and Residencies normalization)
    $createResponse = $this->actingAs($admin, 'api')
        ->postJson('/api/admin/academia/residency/create', [
            'program_name' => 'ECU Brody Medical Program',
            'state_id' => $state->id,
            'location' => 'Greenville',
            'latitude' => 35.6127,
            'longitude' => -77.3664,
            'degree_types' => ['MD', 'MD-DO', 'Residencies'],
        ])
        ->assertCreated()
        ->assertJsonPath('data.degree_types', ['MD', 'Residency']);

    $id = $createResponse->json('data.id');

    // Update with comma-separated string
    $this->actingAs($admin, 'api')
        ->putJson("/api/admin/academia/residency/update/{$id}", [
            'degree_types' => 'DO, MD-PhD',
        ])
        ->assertOk()
        ->assertJsonPath('data.degree_types', ['DO', 'MD-PhD']);

    // Admin filter by degree
    $this->actingAs($admin, 'api')
        ->getJson('/api/admin/academia/residencies?degree=DO')
        ->assertOk()
        ->assertJsonPath('pagination.total', 1)
        ->assertJsonPath('data.0.program_name', 'ECU Brody Medical Program');

    $this->actingAs($admin, 'api')
        ->getJson('/api/admin/academia/residencies?degree=Residency')
        ->assertOk()
        ->assertJsonPath('pagination.total', 0);
});

test('public residencies endpoint matches any of several degrees at once', function (): void {
    $user = makeResidencyActor('user');
    $state = State::create(['name' => 'North Carolina', 'code' => 'NC', 'slug' => 'north-carolina']);

    foreach ([
        'A Residency' => ['Residency'],
        'B Legacy Residency' => ['MD-DO'],
        'C MD-PhD Program' => ['MD-PhD'],
        'D MD Program' => ['MD'],
        'E DO Program' => ['DO'],
        'F MD and DO Program' => ['MD', 'DO'],
    ] as $name => $degrees) {
        AcademiaMedicalResidency::create([
            'state_id' => $state->id,
            'program_name' => $name,
            'location' => 'Durham',
            'degree_types' => $degrees,
        ]);
    }

    $names = fn (string $query): array => collect(
        $this->actingAs($user, 'api')->getJson('/api/states/NC/residencies?'.$query)->assertOk()->json('data')
    )->pluck('program_name')->all();

    // Comma list: a program with both degrees is listed once.
    expect($names('degree=MD,DO'))->toBe(['D MD Program', 'E DO Program', 'F MD and DO Program']);

    // Array form, with the residency group (legacy names included).
    expect($names('degree[]=MD-PhD&degree[]=Residency'))->toBe(['A Residency', 'B Legacy Residency', 'C MD-PhD Program']);

    // "All", blanks and repeats are ignored.
    expect($names('degree=All'))->toHaveCount(6);
    expect($names('degree=DO,,DO,%20'))->toBe(['E DO Program', 'F MD and DO Program']);

    $this->actingAs($user, 'api')
        ->getJson('/api/states/NC/residencies?degree=MD,DO')
        ->assertJsonPath('filters.applied_degree', 'MD,DO')
        ->assertJsonPath('total', 3);
});
