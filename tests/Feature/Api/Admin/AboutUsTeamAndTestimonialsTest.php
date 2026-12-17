<?php

use App\Models\Page;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('public');

    $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);
    Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);

    $this->admin = User::factory()->create(['is_verified' => true]);
    $this->admin->assignRole($adminRole);

    Storage::disk('public')->put('pages/testimonials/ann.jpg', 'a');
    Storage::disk('public')->put('pages/testimonials/bob.jpg', 'b');

    $this->page = Page::create([
        'title' => 'About Us',
        'slug' => 'about-us',
        'is_active' => true,
        'team_members' => [
            // Saved before the switch existed: no is_active key, so it stays visible.
            ['name' => 'Ann', 'title' => 'CEO', 'bio' => '', 'photo' => null],
            ['name' => 'Bob', 'title' => 'CTO', 'bio' => '', 'photo' => null, 'is_active' => false],
        ],
        'testimonials' => [
            ['name' => 'Ann', 'title' => 'Psychologist', 'location' => 'Boston, USA', 'review' => 'Great', 'rating' => 5, 'photo' => 'pages/testimonials/ann.jpg', 'is_active' => true],
            ['name' => 'Bob', 'title' => 'Student', 'location' => 'Austin, USA', 'review' => 'Nice', 'rating' => 4, 'photo' => 'pages/testimonials/bob.jpg', 'is_active' => false],
        ],
    ]);
});

test('admin sees every team member and testimony with its status, and the section switches', function (): void {
    $this->actingAs($this->admin, 'api')
        ->getJson('/api/admin/pages/about-us')
        ->assertOk()
        ->assertJsonCount(2, 'data.team')
        ->assertJsonPath('data.team.0.is_active', true)
        ->assertJsonPath('data.team.1.is_active', false)
        ->assertJsonCount(2, 'data.testimonials')
        ->assertJsonPath('data.testimonials.0.photo', 'pages/testimonials/ann.jpg')
        ->assertJsonPath('data.testimonials.1.is_active', false)
        ->assertJsonPath('data.section_settings', ['team' => true, 'testimonials' => true, 'videos' => true, 'faqs' => true, 'leading_institutions' => true]);
});

test('the public page shows only active team members and testimonies', function (): void {
    $this->getJson('/api/pages/about-us')
        ->assertOk()
        ->assertJsonCount(1, 'data.team')
        ->assertJsonPath('data.team.0.name', 'Ann')
        ->assertJsonCount(1, 'data.testimonials')
        ->assertJsonPath('data.testimonials.0.name', 'Ann')
        ->assertJsonPath('data.testimonials.0.rating', 5)
        ->assertJsonMissingPath('data.testimonials.0.photo');
});

test('a section turned off is empty on the public page but still editable by the admin', function (): void {
    $this->actingAs($this->admin, 'api')
        ->post('/api/admin/pages/about-us', [
            '_method' => 'PUT',
            'section_settings' => ['team' => 'false', 'testimonials' => 'true', 'unknown' => 'false'],
        ], ['Accept' => 'application/json'])
        ->assertOk();

    expect($this->page->fresh()->section_settings)->toBe(['team' => false, 'testimonials' => true]);
    expect($this->page->fresh()->sectionEnabled('videos'))->toBeTrue();

    $this->getJson('/api/pages/about-us')
        ->assertOk()
        ->assertJsonCount(0, 'data.team')
        ->assertJsonCount(1, 'data.testimonials')
        ->assertJsonPath('data.section_settings.team', false);

    $this->actingAs($this->admin, 'api')
        ->getJson('/api/admin/pages/about-us')
        ->assertJsonCount(2, 'data.team');
});

test('tutorial videos turned off are hidden on the public page but still listed for the admin', function (): void {
    $this->page->update(['features_videos' => [
        ['title' => 'Intro', 'source' => 'youtube', 'type' => 'url', 'url' => 'https://youtu.be/abc'],
    ]]);

    $this->getJson('/api/pages/about-us')->assertOk()->assertJsonCount(1, 'data.videos');

    $this->actingAs($this->admin, 'api')
        ->post('/api/admin/pages/about-us', [
            '_method' => 'PUT',
            'section_settings' => ['videos' => '0'],
        ], ['Accept' => 'application/json'])
        ->assertOk();

    $this->getJson('/api/pages/about-us')
        ->assertOk()
        ->assertJsonCount(0, 'data.videos')
        ->assertJsonPath('data.section_settings.videos', false);

    $this->actingAs($this->admin, 'api')
        ->getJson('/api/admin/pages/about-us')
        ->assertJsonPath('data.section_settings.videos', false)
        ->assertJsonCount(1, 'data.videos');
});

test('faq and leading institutions turned off are hidden on the public page but kept for the admin', function (): void {
    $this->page->update([
        'faqs' => [['question' => 'Why?', 'answer' => 'Because.']],
        'leading_institutions' => [['name' => 'MIT', 'description' => '', 'website' => '', 'logo' => null, 'is_active' => true, 'order' => 0]],
    ]);

    $this->getJson('/api/pages/about-us')
        ->assertOk()
        ->assertJsonCount(1, 'data.faqs')
        ->assertJsonCount(1, 'data.leading_institutions');

    $this->actingAs($this->admin, 'api')
        ->post('/api/admin/pages/about-us', [
            '_method' => 'PUT',
            'section_settings' => ['faqs' => '0', 'leading_institutions' => '0'],
        ], ['Accept' => 'application/json'])
        ->assertOk();

    $this->getJson('/api/pages/about-us')
        ->assertOk()
        ->assertJsonCount(0, 'data.faqs')
        ->assertJsonCount(0, 'data.leading_institutions')
        ->assertJsonPath('data.section_settings.faqs', false)
        ->assertJsonPath('data.section_settings.leading_institutions', false);

    $this->actingAs($this->admin, 'api')
        ->getJson('/api/admin/pages/about-us')
        ->assertJsonPath('data.section_settings.faqs', false)
        ->assertJsonCount(1, 'data.faqs')
        ->assertJsonCount(1, 'data.leading_institutions');
});

test('team member status sent over multipart is saved', function (): void {
    $this->actingAs($this->admin, 'api')
        ->post('/api/admin/pages/about-us', [
            '_method' => 'PUT',
            'team' => [
                ['name' => 'Ann', 'title' => 'CEO', 'is_active' => 'false'],
                ['name' => 'Bob', 'title' => 'CTO', 'is_active' => 'true'],
            ],
        ], ['Accept' => 'application/json'])
        ->assertOk();

    $team = $this->page->fresh()->team_members;

    expect($team[0]['is_active'])->toBeFalse()
        ->and($team[1]['is_active'])->toBeTrue();
});

test('one team member can be featured for the home page', function (): void {
    $this->getJson('/api/pages/about-us')
        ->assertOk()
        ->assertJsonPath('data.team.0.is_featured', false);

    $this->actingAs($this->admin, 'api')
        ->post('/api/admin/pages/about-us', [
            '_method' => 'PUT',
            'team' => [
                ['name' => 'Ann', 'title' => 'CEO', 'is_featured' => '0'],
                ['name' => 'Bob', 'title' => 'CTO', 'is_featured' => '1'],
                ['name' => 'Cy', 'title' => 'CFO', 'is_featured' => '1'],
            ],
        ], ['Accept' => 'application/json'])
        ->assertOk();

    expect(array_column($this->page->fresh()->team_members, 'is_featured'))->toBe([false, true, false]);

    $this->getJson('/api/pages/about-us')
        ->assertJsonPath('data.team.1.name', 'Bob')
        ->assertJsonPath('data.team.1.is_featured', true);

    $this->actingAs($this->admin, 'api')
        ->getJson('/api/admin/pages/about-us')
        ->assertJsonPath('data.team.1.is_featured', true)
        ->assertJsonPath('data.team.2.is_featured', false);
});

test('testimonies can be added, reordered and removed, keeping each photo with its row', function (): void {
    $this->actingAs($this->admin, 'api')
        ->post('/api/admin/pages/about-us', [
            '_method' => 'PUT',
            'testimonials' => [
                ['name' => 'Cat', 'title' => 'Researcher', 'location' => 'Denver, USA', 'review' => 'Love it', 'rating' => '3', 'is_active' => 'true', 'photo' => UploadedFile::fake()->image('cat.jpg')],
                ['name' => 'Ann', 'title' => 'Psychologist', 'location' => 'Boston, USA', 'review' => 'Great', 'rating' => '5', 'is_active' => 'false', 'photo' => 'pages/testimonials/ann.jpg'],
            ],
        ], ['Accept' => 'application/json'])
        ->assertOk();

    $testimonials = $this->page->fresh()->testimonials;

    expect($testimonials)->toHaveCount(2)
        ->and($testimonials[0]['name'])->toBe('Cat')
        ->and($testimonials[0]['rating'])->toBe(3)
        ->and($testimonials[0]['is_active'])->toBeTrue()
        ->and($testimonials[0]['photo'])->toStartWith('pages/testimonials/')
        ->and($testimonials[1]['photo'])->toBe('pages/testimonials/ann.jpg')
        ->and($testimonials[1]['is_active'])->toBeFalse();

    Storage::disk('public')->assertExists($testimonials[0]['photo']);
    Storage::disk('public')->assertExists('pages/testimonials/ann.jpg');
    Storage::disk('public')->assertMissing('pages/testimonials/bob.jpg');
});

test('a testimony rating must be between 1 and 5 and its photo must be an image', function (): void {
    $this->actingAs($this->admin, 'api')
        ->putJson('/api/admin/pages/about-us', [
            'testimonials' => [['name' => 'Eve', 'rating' => 9]],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['testimonials.0.rating']);

    $this->actingAs($this->admin, 'api')
        ->post('/api/admin/pages/about-us', [
            '_method' => 'PUT',
            'testimonials' => [['name' => 'Eve', 'photo' => UploadedFile::fake()->create('cv.pdf', 10, 'application/pdf')]],
        ], ['Accept' => 'application/json'])
        ->assertUnprocessable();
});

test('only admins can change testimonies', function (): void {
    $user = User::factory()->create(['is_verified' => true]);
    $user->assignRole('user');

    $this->actingAs($user, 'api')
        ->putJson('/api/admin/pages/about-us', ['testimonials' => []])
        ->assertForbidden();
});
