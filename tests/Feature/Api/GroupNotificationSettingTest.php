<?php

use App\Models\Group;
use App\Models\GroupUser;
use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);

    $this->member = User::factory()->create(['is_verified' => true]);
    $this->member->assignRole('user');
    UserProfile::create(['user_id' => $this->member->id]);

    $this->group = Group::create([
        'name' => 'Notify Group',
        'description' => 'Group description',
        'industry' => ['Technology'],
        'creator_id' => User::factory()->create()->id,
        'type' => 'public',
        'discoverability' => 'listed',
    ]);

    $this->group->members()->attach($this->member->id, ['role' => 'member', 'notification_status' => true]);
});

function groupNotificationStatus(Group $group, User $user): bool
{
    return (bool) GroupUser::query()
        ->where('group_id', $group->id)
        ->where('user_id', $user->id)
        ->value('notification_status');
}

test('choosing the setting that is already on keeps it on', function (): void {
    $this->actingAs($this->member, 'api')
        ->postJson("/api/group/{$this->group->id}/toggle-notification", ['notification_status' => true])
        ->assertOk()
        ->assertJsonPath('data.notification_status', true);

    expect(groupNotificationStatus($this->group, $this->member))->toBeTrue();
});

test('choosing off turns group notifications off', function (): void {
    $this->actingAs($this->member, 'api')
        ->postJson("/api/group/{$this->group->id}/toggle-notification", ['notification_status' => false])
        ->assertOk()
        ->assertJsonPath('data.notification_status', false);

    expect(groupNotificationStatus($this->group, $this->member))->toBeFalse();
});

test('sending no value still toggles the setting', function (): void {
    $this->actingAs($this->member, 'api')
        ->postJson("/api/group/{$this->group->id}/toggle-notification")
        ->assertOk();

    expect(groupNotificationStatus($this->group, $this->member))->toBeFalse();
});
