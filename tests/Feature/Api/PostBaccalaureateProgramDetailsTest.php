<?php

declare(strict_types=1);

use App\Models\AcademiaPostBaccalaureateCategory;
use App\Models\AcademiaPostBaccalaureateProgram;
use App\Models\State;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function makeProgramDetailsActor(string $roleName): User
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $role = Role::firstOrCreate(['name' => $roleName, 'guard_name' => 'api']);
    $user = User::factory()->create(['is_verified' => true]);
    $user->assignRole($role);

    if ($roleName === 'user') {
        UserProfile::create(['user_id' => $user->id, 'country' => 'United States']);
    }

    return $user;
}

function pbdCategory(string $name): AcademiaPostBaccalaureateCategory
{
    return AcademiaPostBaccalaureateCategory::firstOrCreate(
        ['name' => $name],
        ['sort_order' => 50, 'is_active' => true]
    );
}

function pbdProgram(State $state, string $name, array $categoryNames, ?string $details = null): AcademiaPostBaccalaureateProgram
{
    $program = AcademiaPostBaccalaureateProgram::create([
        'state_id' => $state->id,
        'program_name' => $name,
        'program_details' => $details,
        'location' => 'Durham',
        'latitude' => '36.0014',
        'longitude' => '-78.9382',
    ]);
    $program->categories()->sync(array_map(fn (string $n): int => pbdCategory($n)->id, $categoryNames));

    return $program;
}

test('admin can save program details, which are trimmed and optional', function (): void {
    $admin = makeProgramDetailsActor('admin');
    $state = State::create(['name' => 'North Carolina', 'code' => 'NC', 'slug' => 'north-carolina']);
    $smp = pbdCategory("Special Master's Program (SMP)");

    $created = $this->actingAs($admin, 'api')
        ->postJson('/api/admin/academia/post-baccalaureate/create', [
            'program_name' => 'Duke University School of Medicine',
            'program_details' => '  MS in Biomedical Sciences  ',
            'state_id' => $state->id,
            'location' => 'Durham',
            'latitude' => '36.0014',
            'longitude' => '-78.9382',
            'category_ids' => [$smp->id],
        ])
        ->assertCreated()
        ->assertJsonPath('data.program_details', 'MS in Biomedical Sciences')
        ->assertJsonPath('data.location', 'Durham');

    $id = $created->json('data.id');

    // Other fields can be updated without touching the details.
    $this->actingAs($admin, 'api')
        ->putJson("/api/admin/academia/post-baccalaureate/update/{$id}", ['location' => 'Durham, NC'])
        ->assertOk()
        ->assertJsonPath('data.program_details', 'MS in Biomedical Sciences');

    // An empty value clears them.
    $this->actingAs($admin, 'api')
        ->putJson("/api/admin/academia/post-baccalaureate/update/{$id}", ['program_details' => '   '])
        ->assertOk()
        ->assertJsonPath('data.program_details', null);

    $this->actingAs($admin, 'api')
        ->putJson("/api/admin/academia/post-baccalaureate/update/{$id}", ['program_details' => str_repeat('a', 256)])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['program_details']);
});

test('the website returns program details and finds programs by them', function (): void {
    $user = makeProgramDetailsActor('user');
    $admin = makeProgramDetailsActor('admin');
    $state = State::create(['name' => 'North Carolina', 'code' => 'NC', 'slug' => 'north-carolina']);

    pbdProgram($state, 'Duke University School of Medicine', ["Special Master's Program (SMP)"], 'MS in Biomedical Sciences');
    pbdProgram($state, 'Guilford College', ['Academic Enhancement Program'], 'Post-Bacc Pre-Medical Program');

    $this->actingAs($user, 'api')
        ->getJson('/api/states/NC/post-baccalaureate-programs?search=Biomedical')
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.program_name', 'Duke University School of Medicine')
        ->assertJsonPath('data.0.program_details', 'MS in Biomedical Sciences');

    $this->actingAs($admin, 'api')
        ->getJson('/api/admin/academia/post-baccalaureate?search=Pre-Medical')
        ->assertOk()
        ->assertJsonPath('pagination.total', 1)
        ->assertJsonPath('data.0.program_name', 'Guilford College');
});

test('the degree clean-up moves degrees into program details and deletes the emptied degree categories', function (): void {
    $state = State::create(['name' => 'North Carolina', 'code' => 'NC', 'slug' => 'north-carolina']);

    $duke = pbdProgram($state, 'Duke University School of Medicine', ['MS', "Special Master's Program (SMP)"]);
    $meredith = pbdProgram($state, 'Meredith College', ['MA', "Special Master's Program (SMP)", 'Career Changer Program']);
    $filled = pbdProgram($state, 'High Point University', ['MHS', "Special Master's Program (SMP)"], 'MHS in Health Sciences');
    $guilford = pbdProgram($state, 'Guilford College', ['Post-Bacc Program', 'Academic Enhancement Program']);
    $onlyDegree = pbdProgram($state, 'Only Degree University', ['MBS']);

    $categoriesBefore = AcademiaPostBaccalaureateCategory::count();

    // A dry run saves nothing.
    $this->artisan('academia:move-postbacc-degrees', ['--dry-run' => true])->assertSuccessful();
    expect($duke->fresh()->program_details)->toBeNull()
        ->and($duke->fresh()->categories->pluck('name')->all())->toContain('MS')
        ->and(AcademiaPostBaccalaureateCategory::count())->toBe($categoriesBefore);

    $this->artisan('academia:move-postbacc-degrees')->assertSuccessful();

    expect($duke->fresh()->program_details)->toBe('MS')
        ->and($duke->fresh()->categories->pluck('name')->all())->toBe(["Special Master's Program (SMP)"])
        ->and($meredith->fresh()->program_details)->toBe('MA')
        ->and($meredith->fresh()->categories->pluck('name')->sort()->values()->all())
        ->toBe(['Career Changer Program', "Special Master's Program (SMP)"])
        // Details the admin already wrote are kept.
        ->and($filled->fresh()->program_details)->toBe('MHS in Health Sciences')
        ->and($filled->fresh()->categories->pluck('name')->all())->toBe(["Special Master's Program (SMP)"])
        // Programs without a degree are untouched.
        ->and($guilford->fresh()->program_details)->toBeNull()
        ->and($guilford->fresh()->categories)->toHaveCount(2)
        // A program would be left without a category, so it is skipped.
        ->and($onlyDegree->fresh()->categories->pluck('name')->all())->toBe(['MBS'])
        ->and($onlyDegree->fresh()->program_details)->toBeNull();

    expect(AcademiaPostBaccalaureateCategory::where('name', 'MS')->exists())->toBeFalse()
        ->and(AcademiaPostBaccalaureateCategory::where('name', 'MA')->exists())->toBeFalse()
        ->and(AcademiaPostBaccalaureateCategory::where('name', 'MHS')->exists())->toBeFalse()
        // Still used by the skipped program.
        ->and(AcademiaPostBaccalaureateCategory::where('name', 'MBS')->exists())->toBeTrue()
        ->and(AcademiaPostBaccalaureateCategory::where('name', "Special Master's Program (SMP)")->exists())->toBeTrue();

    expect(AcademiaPostBaccalaureateProgram::count())->toBe(5);

    // Running it again changes nothing.
    $this->artisan('academia:move-postbacc-degrees')->assertSuccessful();
    expect($duke->fresh()->program_details)->toBe('MS')
        ->and(AcademiaPostBaccalaureateProgram::count())->toBe(5);
});

test('the website can filter programs by several categories at once', function (): void {
    $user = makeProgramDetailsActor('user');
    $state = State::create(['name' => 'North Carolina', 'code' => 'NC', 'slug' => 'north-carolina']);

    pbdProgram($state, 'Campbell University', ['Career Changer Program']);
    pbdProgram($state, 'Guilford College', ['Academic Enhancement Program']);
    pbdProgram($state, 'Meredith College', ['Career Changer Program', 'Academic Enhancement Program']);
    pbdProgram($state, 'Duke University', ["Special Master's Program (SMP)"]);

    $career = pbdCategory('Career Changer Program')->id;
    $enhancement = pbdCategory('Academic Enhancement Program')->id;

    // Any of the chosen categories; a program with both is listed once.
    $this->actingAs($user, 'api')
        ->getJson("/api/states/NC/post-baccalaureate-programs?categories[]={$career}&categories[]={$enhancement}")
        ->assertOk()
        ->assertJsonPath('total', 3)
        ->assertJsonPath('data.*.program_name', ['Campbell University', 'Guilford College', 'Meredith College'])
        ->assertJsonPath('filters.applied_categories', [$career, $enhancement]);

    // A comma-separated list works too.
    $this->actingAs($user, 'api')
        ->getJson("/api/states/NC/post-baccalaureate-programs?categories={$career},{$enhancement}")
        ->assertOk()
        ->assertJsonPath('total', 3);

    // One category, the same as before.
    $this->actingAs($user, 'api')
        ->getJson("/api/states/NC/post-baccalaureate-programs?categories[]={$career}")
        ->assertOk()
        ->assertJsonPath('total', 2);

    // The old single-category parameter still works.
    $this->actingAs($user, 'api')
        ->getJson('/api/states/NC/post-baccalaureate-programs?category='.urlencode("Special Master's Program (SMP)"))
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.program_name', 'Duke University');

    // Junk values are ignored, so everything is listed.
    $this->actingAs($user, 'api')
        ->getJson('/api/states/NC/post-baccalaureate-programs?categories[]=abc&categories[]=-1')
        ->assertOk()
        ->assertJsonPath('total', 4);
});
