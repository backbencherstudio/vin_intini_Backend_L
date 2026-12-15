<?php

use App\Models\Page;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('public');

    $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);
    Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);

    $this->admin = User::factory()->create(['is_verified' => true]);
    $this->admin->assignRole($adminRole);

    Storage::disk('public')->put('pages/team/ann.jpg', 'a');
    Storage::disk('public')->put('pages/team/bob.jpg', 'b');
    Storage::disk('public')->put('pages/team/cat.jpg', 'c');

    $this->page = Page::create([
        'title' => 'About Us',
        'slug' => 'about-us',
        'team_members' => [
            ['name' => 'Ann', 'title' => 'CEO', 'bio' => 'Ann bio', 'photo' => 'pages/team/ann.jpg'],
            ['name' => 'Bob', 'title' => 'CTO', 'bio' => 'Bob bio', 'photo' => 'pages/team/bob.jpg'],
            ['name' => 'Cat', 'title' => 'CFO', 'bio' => 'Cat bio', 'photo' => 'pages/team/cat.jpg'],
        ],
        'features_videos' => [
            ['title' => 'One', 'source' => 'url', 'type' => 'youtube_video', 'url' => 'https://youtu.be/aaaaaaaaaaa', 'path' => null, 'thumbnail' => null],
            ['title' => 'Two', 'source' => 'url', 'type' => 'youtube_video', 'url' => 'https://youtu.be/bbbbbbbbbbb', 'path' => null, 'thumbnail' => null],
        ],
        'leading_institutions' => [
            ['name' => 'Uni', 'description' => '', 'website' => '', 'logo' => null, 'is_active' => true],
        ],
    ]);
});

test('admin page exposes the stored team photo path for round-tripping', function (): void {
    $this->actingAs($this->admin, 'api')
        ->getJson('/api/admin/pages/about-us')
        ->assertOk()
        ->assertJsonPath('data.team.0.photo', 'pages/team/ann.jpg');
});

test('removing and reordering team members keeps each photo with its member', function (): void {
    $this->actingAs($this->admin, 'api')
        ->putJson('/api/admin/pages/about-us', [
            'title' => 'About Us',
            'team' => [
                ['name' => 'Cat', 'title' => 'CFO', 'bio' => '', 'photo' => 'pages/team/cat.jpg'],
                ['name' => 'Ann', 'title' => 'CEO', 'bio' => 'Ann bio', 'photo' => 'pages/team/ann.jpg'],
            ],
        ])
        ->assertOk();

    $team = $this->page->fresh()->team_members;

    expect($team)->toHaveCount(2)
        ->and($team[0]['name'])->toBe('Cat')
        ->and($team[0]['photo'])->toBe('pages/team/cat.jpg')
        ->and($team[0]['bio'])->toBeNull()
        ->and($team[1]['photo'])->toBe('pages/team/ann.jpg');

    Storage::disk('public')->assertMissing('pages/team/bob.jpg');
    Storage::disk('public')->assertExists('pages/team/cat.jpg');
});

test('a photo path the page does not own is ignored', function (): void {
    Storage::disk('public')->put('other/secret.jpg', 'x');

    $this->actingAs($this->admin, 'api')
        ->putJson('/api/admin/pages/about-us', [
            'team' => [['name' => 'Eve', 'photo' => 'other/secret.jpg']],
        ])
        ->assertOk();

    expect($this->page->fresh()->team_members[0]['photo'])->toBeNull();
});

test('clearing every team member and video empties the lists', function (): void {
    $this->actingAs($this->admin, 'api')
        ->putJson('/api/admin/pages/about-us', ['team' => [], 'videos' => []])
        ->assertOk();

    $page = $this->page->fresh();

    expect($page->team_members)->toBe([])
        ->and($page->features_videos)->toBe([]);
});

test('an empty list sent as a blank multipart field clears it', function (): void {
    $this->actingAs($this->admin, 'api')
        ->post('/api/admin/pages/about-us', ['_method' => 'PUT', 'team' => ''], ['Accept' => 'application/json'])
        ->assertOk();

    expect($this->page->fresh()->team_members)->toBe([]);
});

test('a leading institution sent as inactive over multipart stays inactive', function (): void {
    $this->actingAs($this->admin, 'api')
        ->post('/api/admin/pages/about-us', [
            '_method' => 'PUT',
            'leading_institutions' => [['name' => 'Uni', 'is_active' => 'false']],
        ], ['Accept' => 'application/json'])
        ->assertOk();

    expect($this->page->fresh()->leading_institutions[0]['is_active'])->toBeFalse();
});
