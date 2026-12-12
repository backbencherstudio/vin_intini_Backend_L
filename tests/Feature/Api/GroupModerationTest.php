<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Education;
use App\Models\Group;
use App\Models\Institution;
use App\Models\Post;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\UserReport;
use App\Notifications\GroupModerationNotification;
use App\Notifications\ReportOutcomeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Group reporting, admin group management (suspend / restore) and the
 * moderation queue's assignment and bulk decisions.
 */
class GroupModerationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $creator;

    private User $member;

    private Group $group;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);

        $this->admin = $this->person('admin');
        $this->creator = $this->person();
        $this->member = $this->person();

        $this->group = Group::create([
            'name' => 'Brain Talk',
            'description' => 'Neuroscience chat',
            'industry' => ['Neuroscience'],
            'creator_id' => $this->creator->id,
            'type' => 'public',
            'discoverability' => 'listed',
        ]);
        $this->group->members()->attach($this->creator->id, ['role' => 'admin', 'status' => 'active']);
        $this->group->members()->attach($this->member->id, ['role' => 'member', 'status' => 'active']);
    }

    private function person(string $role = 'user'): User
    {
        $user = User::factory()->create(['is_verified' => true, 'profile_image' => 'profile_photos/test.jpg']);
        $user->assignRole($role);

        UserProfile::create([
            'user_id' => $user->id,
            'interests' => ['Neuroscience'],
            'about' => 'Bio',
            'setup_education_completed' => true,
            'setup_alerts_completed' => true,
        ]);

        $institution = Institution::firstOrCreate(
            ['name' => 'Test University'],
            ['type' => 'University', 'country' => 'Bangladesh', 'is_verified' => true],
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

        return $user;
    }

    private function groupPost(): Post
    {
        $post = Post::create(['user_id' => $this->creator->id, 'description' => 'Inside the group', 'visibility' => 'groups']);
        $post->groups()->attach($this->group->id);

        return $post;
    }

    public function test_a_reported_group_is_suspended_hidden_and_restored(): void
    {
        Notification::fake();
        $post = $this->groupPost();
        $secondReporter = $this->person();

        $reportId = $this->actingAs($this->member, 'api')
            ->postJson('/api/reports', ['reportable_type' => 'group', 'reportable_id' => $this->group->id, 'reason' => 'hate_speech'])
            ->assertCreated()
            ->json('data.report_id');
        // Public groups can be reported by anyone who can see them, by slug too.
        $this->actingAs($secondReporter, 'api')
            ->postJson('/api/reports', ['reportable_type' => 'group', 'reportable_id' => $this->group->slug, 'reason' => 'spam'])
            ->assertCreated();
        // The creator cannot report their own group.
        $this->actingAs($this->creator, 'api')
            ->postJson('/api/reports', ['reportable_type' => 'group', 'reportable_id' => $this->group->id, 'reason' => 'spam'])
            ->assertStatus(422);

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/reports/{$reportId}")
            ->assertOk()
            ->assertJsonPath('data.reported_user.id', $this->creator->id)
            ->assertJsonPath('data.target_preview.type', 'group')
            ->assertJsonPath('data.target_preview.title', 'Brain Talk');

        $this->actingAs($this->admin, 'api')
            ->patchJson("/api/admin/user-manage/reports/{$reportId}/status", [
                'status' => 'resolved',
                'moderation_action' => 'remove_content',
                'admin_note' => 'Hateful posts allowed to stay',
            ])
            ->assertOk();

        $this->assertNotNull($this->group->fresh()->suspended_at);
        $this->assertSame('Hateful posts allowed to stay', $this->group->fresh()->suspension_reason);
        $this->assertSame(0, UserReport::whereIn('status', UserReport::OPEN_STATUSES)->count());
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'admin.group.suspended']);
        Notification::assertSentTo($this->creator, GroupModerationNotification::class, fn (GroupModerationNotification $n): bool => $n->suspended);
        foreach ([$this->member, $secondReporter] as $reporter) {
            Notification::assertSentTo(
                $reporter,
                ReportOutcomeNotification::class,
                fn (ReportOutcomeNotification $n): bool => $n->outcome === ReportOutcomeNotification::OUTCOME_ACTION_TAKEN,
            );
        }

        // Gone for members: page, posts, joining, pickers and suggestions.
        $this->actingAs($this->member, 'api')->getJson("/api/group-show/{$this->group->id}")->assertNotFound();
        $this->actingAs($this->member, 'api')->getJson("/api/group-posts/{$this->group->id}")->assertNotFound();
        $this->actingAs($secondReporter, 'api')->postJson('/api/group/join', ['group_id' => $this->group->id])->assertNotFound();
        $this->assertNotContains($this->group->id, $this->actingAs($this->member, 'api')->getJson('/api/group-list')->json('data.*.id'));
        $this->assertNotContains($this->group->id, $this->actingAs($secondReporter, 'api')->getJson('/api/groups-suggestions')->json('data.*.id') ?? []);
        $this->assertNull(Post::find($post->id));
        $this->assertNotNull(Post::withModerated()->find($post->id));

        // The creator still sees the group, with the reason.
        $this->actingAs($this->creator, 'api')
            ->getJson("/api/group-show/{$this->group->id}")
            ->assertOk()
            ->assertJsonPath('data.moderation.is_suspended', true)
            ->assertJsonPath('data.moderation.suspension_reason', 'Hateful posts allowed to stay');

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/groups/{$this->group->id}/restore")
            ->assertOk()
            ->assertJsonPath('data.is_suspended', false);

        $this->assertNotNull(Post::find($post->id));
        $this->actingAs($this->member, 'api')->getJson("/api/group-show/{$this->group->id}")->assertOk();
        Notification::assertSentTo($this->creator, GroupModerationNotification::class, fn (GroupModerationNotification $n): bool => ! $n->suspended);
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'admin.group.restored']);
    }

    public function test_a_suspended_group_is_locked_for_its_admins(): void
    {
        Notification::fake();
        $this->group->forceFill(['suspended_at' => now(), 'suspension_reason' => 'Spam'])->save();

        $this->actingAs($this->creator, 'api')
            ->postJson("/api/group-update/{$this->group->id}", ['name' => 'Renamed', 'description' => 'New'])
            ->assertForbidden();
        $this->actingAs($this->creator, 'api')
            ->postJson("/api/group-images/{$this->group->id}", ['logo' => UploadedFile::fake()->image('logo.png')])
            ->assertForbidden();
        $this->actingAs($this->creator, 'api')
            ->postJson("/api/groups/{$this->group->id}/ban/{$this->member->id}")
            ->assertForbidden();
        $this->actingAs($this->creator, 'api')
            ->postJson('/api/posts', ['description' => 'Still here', 'visibility' => 'groups', 'who_can_comment' => 'anyone', 'group_ids' => [$this->group->id]])
            ->assertForbidden();

        $this->assertSame('Brain Talk', $this->group->fresh()->name);
        $this->assertDatabaseHas('group_users', ['group_id' => $this->group->id, 'user_id' => $this->member->id, 'status' => 'active']);

        // Once restored, the creator manages the group again.
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/groups/{$this->group->id}/restore")->assertOk();
        $this->actingAs($this->creator, 'api')
            ->postJson("/api/group-update/{$this->group->id}", ['name' => 'Renamed', 'description' => 'New'])
            ->assertOk();
    }

    public function test_private_groups_can_only_be_reported_by_members(): void
    {
        $this->group->update(['type' => 'private']);
        $outsider = $this->person();

        $this->actingAs($outsider, 'api')
            ->postJson('/api/reports', ['reportable_type' => 'group', 'reportable_id' => $this->group->id, 'reason' => 'spam'])
            ->assertNotFound();
        $this->actingAs($this->member, 'api')
            ->postJson('/api/reports', ['reportable_type' => 'group', 'reportable_id' => $this->group->id, 'reason' => 'spam'])
            ->assertCreated();
    }

    public function test_admins_manage_groups_from_group_management(): void
    {
        Notification::fake();
        $this->groupPost();
        $other = Group::create([
            'name' => 'Quiet Corner',
            'description' => 'Nothing to see',
            'creator_id' => $this->member->id,
            'type' => 'private',
            'discoverability' => 'unlisted',
        ]);

        $this->actingAs($this->member, 'api')->getJson('/api/admin/groups')->assertForbidden();

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/groups?search=Brain')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.members_count', 2)
            ->assertJsonPath('data.0.posts_count', 1)
            ->assertJsonPath('summary.total_groups', 2)
            ->assertJsonPath('summary.private_groups', 1);

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/groups/{$other->id}/suspend", ['reason' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/groups/{$other->id}/suspend", ['reason' => 'Used for spam campaigns'])
            ->assertOk()
            ->assertJsonPath('data.is_suspended', true);
        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/groups/{$other->id}/suspend", ['reason' => 'Again'])
            ->assertStatus(422);

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/groups?status=suspended')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $other->id)
            ->assertJsonPath('data.0.suspension_reason', 'Used for spam campaigns');

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/groups/{$this->group->id}")
            ->assertOk()
            ->assertJsonPath('data.counts.active_members', 2)
            ->assertJsonPath('data.counts.posts', 1)
            ->assertJsonPath('data.admins.0.id', $this->creator->id);

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/groups/{$this->group->id}/members")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.is_creator', true);

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/groups/{$this->group->id}/members?status=active")
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/groups/{$this->group->id}/members?status=banned")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_reports_can_be_assigned_and_decided_in_bulk(): void
    {
        Notification::fake();
        $reporters = [$this->person(), $this->person(), $this->person()];
        $reports = collect($reporters)->map(fn (User $reporter): UserReport => UserReport::create([
            'reporter_id' => $reporter->id,
            'reported_user_id' => $this->creator->id,
            'reportable_type' => UserReport::TYPE_USER,
            'reportable_id' => $this->creator->id,
            'reason' => 'spam',
            'status' => UserReport::STATUS_PENDING,
        ]));
        $reports[2]->update(['status' => UserReport::STATUS_RESOLVED, 'reviewed_at' => now()]);

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/reports/{$reports[0]->id}/assign", ['assignee_id' => $this->member->id])
            ->assertStatus(422);
        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/reports/{$reports[0]->id}/assign", ['assignee_id' => $this->admin->id])
            ->assertOk()
            ->assertJsonPath('data.assignee.id', $this->admin->id);

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/reports?status=open&assigned=me')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $reports[0]->id)
            ->assertJsonPath('summary.assigned_to_me_open', 1)
            ->assertJsonPath('summary.unassigned_open', 1);

        $this->actingAs($this->admin, 'api')
            ->postJson('/api/admin/user-manage/reports/bulk', ['ids' => $reports->pluck('id')->all(), 'action' => 'dismiss'])
            ->assertOk()
            ->assertJsonPath('updated', 2)
            ->assertJsonPath('skipped', 1);

        $this->assertSame(UserReport::STATUS_DISMISSED, $reports[0]->fresh()->status);
        $this->assertSame(UserReport::STATUS_RESOLVED, $reports[2]->fresh()->status);
        Notification::assertSentTo(
            $reporters[1],
            ReportOutcomeNotification::class,
            fn (ReportOutcomeNotification $n): bool => $n->outcome === ReportOutcomeNotification::OUTCOME_NO_VIOLATION,
        );
        Notification::assertNotSentTo($reporters[2], ReportOutcomeNotification::class);
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'admin.report.bulk_decided']);

        // Bulk never takes content down.
        $this->actingAs($this->admin, 'api')
            ->postJson('/api/admin/user-manage/reports/bulk', ['ids' => [$reports[0]->id], 'action' => 'remove_content'])
            ->assertStatus(422);
    }
}
