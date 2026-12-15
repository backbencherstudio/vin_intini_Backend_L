<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\Education;
use App\Models\Institution;
use App\Models\Post;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\UserReport;
use App\Notifications\AdminModerationAlertNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Administrators are alerted when Trust & Safety work arrives, the alerts
 * stay out of the member notification center, and sanctions always carry a
 * reason the owner can read.
 */
class AdminModerationAlertTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $reporter;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);

        $this->admin = $this->member('admin');
        $this->reporter = $this->member();
        $this->owner = $this->member();
    }

    private function member(string $role = 'user'): User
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

    private function publicPost(): Post
    {
        return Post::create(['user_id' => $this->owner->id, 'description' => 'Buy cheap followers', 'visibility' => 'public']);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function report(User $as, array $payload): TestResponse
    {
        return $this->actingAs($as, 'api')->postJson('/api/reports', $payload);
    }

    public function test_a_new_report_alerts_every_admin_but_not_members(): void
    {
        Notification::fake();
        $secondAdmin = $this->member('admin');
        $post = $this->publicPost();

        $reportId = $this->report($this->reporter, ['reportable_type' => 'post', 'reportable_id' => $post->id, 'reason' => 'spam'])
            ->assertCreated()
            ->json('data.report_id');

        foreach ([$this->admin, $secondAdmin] as $admin) {
            Notification::assertSentTo(
                $admin,
                AdminModerationAlertNotification::class,
                fn (AdminModerationAlertNotification $n): bool => $n->kind === 'report'
                    && $n->details['report_id'] === $reportId
                    && $n->actionUrl === "/dashboard/safety-reports?report={$reportId}"
                    && ! $n->isHighPriority,
            );
        }
        Notification::assertNotSentTo([$this->reporter, $this->owner], AdminModerationAlertNotification::class);
    }

    public function test_a_pile_on_alerts_once_unless_it_turns_high_priority(): void
    {
        Notification::fake();
        $post = $this->publicPost();

        $this->report($this->reporter, ['reportable_type' => 'post', 'reportable_id' => $post->id, 'reason' => 'spam'])->assertCreated();
        $this->report($this->member(), ['reportable_type' => 'post', 'reportable_id' => $post->id, 'reason' => 'spam'])->assertCreated();
        Notification::assertSentToTimes($this->admin, AdminModerationAlertNotification::class, 1);

        $this->report($this->member(), ['reportable_type' => 'post', 'reportable_id' => $post->id, 'reason' => 'harassment'])->assertCreated();
        Notification::assertSentToTimes($this->admin, AdminModerationAlertNotification::class, 2);
        Notification::assertSentTo(
            $this->admin,
            AdminModerationAlertNotification::class,
            fn (AdminModerationAlertNotification $n): bool => $n->isHighPriority && $n->details['open_reports_on_item'] === 3,
        );

        $this->report($this->member(), ['reportable_type' => 'post', 'reportable_id' => $post->id, 'reason' => 'scam'])->assertCreated();
        Notification::assertSentToTimes($this->admin, AdminModerationAlertNotification::class, 2);
    }

    public function test_an_appeal_alerts_admins(): void
    {
        Notification::fake();
        $post = $this->publicPost();
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/posts/{$post->id}/hide", ['reason' => 'Looks like spam'])->assertOk();

        $this->actingAs($this->owner, 'api')
            ->postJson("/api/my-moderated-posts/{$post->id}/appeal", ['message' => 'This is peer-reviewed research, not spam.'])
            ->assertCreated();

        Notification::assertSentTo(
            $this->admin,
            AdminModerationAlertNotification::class,
            fn (AdminModerationAlertNotification $n): bool => $n->kind === 'appeal' && $n->details['post_id'] === $post->id,
        );
    }

    public function test_admin_alerts_only_appear_in_the_admin_bell(): void
    {
        $post = $this->publicPost();
        $this->report($this->reporter, ['reportable_type' => 'post', 'reportable_id' => $post->id, 'reason' => 'hate_speech'])->assertCreated();

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'AdminModerationAlertNotification')
            ->assertJsonPath('data.0.data.audience', 'admin')
            ->assertJsonPath('data.0.data.is_high_priority', true)
            ->assertJsonPath('stats.unread_notifications', 1);

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/notifications/unread-count')
            ->assertJsonPath('data.unread_count', 1);

        // A member's own notification never leaks into the admin bell, and vice versa.
        $this->owner->notifications()->create([
            'id' => (string) Str::uuid(),
            'type' => 'App\\Notifications\\PostLikedNotification',
            'data' => ['type' => 'PostLikedNotification', 'message' => 'liked your post'],
        ]);
        $this->actingAs($this->owner, 'api')
            ->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', 'PostLikedNotification');

        $this->actingAs($this->admin, 'api')
            ->postJson('/api/admin/notifications/mark-all-as-read')
            ->assertOk()
            ->assertJsonPath('data.updated_count', 1);

        $this->actingAs($this->owner, 'api')->getJson('/api/admin/notifications')->assertForbidden();
    }

    public function test_a_sanction_needs_a_reason_and_changes_nothing_without_one(): void
    {
        Notification::fake();
        $post = $this->publicPost();
        $reportId = $this->report($this->reporter, ['reportable_type' => 'post', 'reportable_id' => $post->id, 'reason' => 'spam'])->json('data.report_id');

        $this->actingAs($this->admin, 'api')
            ->patchJson("/api/admin/user-manage/reports/{$reportId}/status", [
                'status' => 'resolved',
                'moderation_action' => 'remove_content_and_suspend_owner',
                'admin_note' => '  ',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('admin_note');

        $this->assertFalse(Post::withModerated()->find($post->id)->isHidden());
        $this->assertFalse((bool) $this->owner->fresh()->is_suspended);
        $this->assertSame(UserReport::STATUS_PENDING, UserReport::find($reportId)->status);

        // A sanction always closes the report.
        $this->actingAs($this->admin, 'api')
            ->patchJson("/api/admin/user-manage/reports/{$reportId}/status", [
                'status' => 'reviewed',
                'moderation_action' => 'remove_content',
                'admin_note' => 'Spam post',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }

    public function test_a_profile_cannot_be_removed_only_suspended(): void
    {
        Notification::fake();
        $reportId = $this->report($this->reporter, ['reportable_type' => 'user', 'reportable_id' => $this->owner->id, 'reason' => 'impersonation'])
            ->assertCreated()
            ->json('data.report_id');

        $this->actingAs($this->admin, 'api')
            ->patchJson("/api/admin/user-manage/reports/{$reportId}/status", [
                'status' => 'resolved',
                'moderation_action' => 'remove_content',
                'admin_note' => 'Fake profile',
            ])
            ->assertStatus(422);

        $this->assertSame(UserReport::STATUS_PENDING, UserReport::find($reportId)->status);
    }
}
