<?php

use App\Models\Publication;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);

    $this->viewer = User::factory()->create(['is_verified' => true]);
    $this->viewer->assignRole('user');
    UserProfile::create(['user_id' => $this->viewer->id]);
    $this->creator = User::factory()->create(['is_verified' => true]);
});

test('publication feed returns numbered pages when a page is asked for', function (): void {
    Publication::factory()->count(25)->create([
        'creator_id' => $this->creator->id,
        'network_type' => 'psychology',
        'status' => 'active',
    ]);

    $first = $this->actingAs($this->viewer, 'api')
        ->getJson('/api/publications/feed?network_type=psychology&per_page=10&page=1')
        ->assertOk()
        ->assertJsonPath('pagination.current_page', 1)
        ->assertJsonPath('pagination.last_page', 3)
        ->assertJsonPath('pagination.total', 25)
        ->assertJsonPath('pagination.from', 1)
        ->assertJsonPath('pagination.to', 10);
    expect($first->json('data'))->toHaveCount(10);

    $last = $this->actingAs($this->viewer, 'api')
        ->getJson('/api/publications/feed?network_type=psychology&per_page=10&page=3')
        ->assertOk()
        ->assertJsonPath('pagination.from', 21)
        ->assertJsonPath('pagination.to', 25)
        ->assertJsonPath('pagination.has_more_pages', false);
    expect($last->json('data'))->toHaveCount(5);

    $ids = collect($first->json('data'))->pluck('id')->merge(collect($last->json('data'))->pluck('id'));
    expect($ids->unique())->toHaveCount(15);
});

test('publication feed keeps cursor pages when no page is sent', function (): void {
    Publication::factory()->count(12)->create([
        'creator_id' => $this->creator->id,
        'network_type' => 'psychology',
        'status' => 'active',
    ]);

    $response = $this->actingAs($this->viewer, 'api')
        ->getJson('/api/publications/feed?network_type=psychology&per_page=10')
        ->assertOk()
        ->assertJsonPath('pagination.has_more_pages', true)
        ->assertJsonMissingPath('pagination.current_page');

    expect($response->json('pagination.next_cursor'))->not->toBeNull();
});
