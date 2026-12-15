<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Models\Conversation;
use App\Models\Industry;
use App\Models\IndustryConversation;
use App\Models\User;
use App\Models\UserBlock;
use App\Models\UserReport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class UserReportModerationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $adminRole = Role::create(['name' => 'admin', 'guard_name' => 'api']);
        Role::create(['name' => 'user', 'guard_name' => 'api']);

        $this->admin = User::factory()->create([
            'first_name' => 'Super',
            'last_name' => 'Admin',
        ]);
        $this->admin->assignRole($adminRole);
    }

    public function test_non_admin_cannot_access_user_report_endpoints(): void
    {
        $regularUser = User::factory()->create();
        $regularUser->assignRole('user');

        $this->getJson('/api/admin/user-manage/reports')->assertUnauthorized();
        $this->actingAs($regularUser, 'api')
            ->getJson('/api/admin/user-manage/reports')
            ->assertForbidden();
    }

    public function test_admin_can_list_filter_and_inspect_report_with_conversation_context(): void
    {
        $reporter = User::factory()->create([
            'first_name' => 'Alice',
            'last_name' => 'Reporter',
            'username' => 'alice-reporter',
        ]);
        $badActor = User::factory()->create([
            'first_name' => 'Bob',
            'last_name' => 'Spammer',
            'username' => 'bob-spammer',
        ]);

        $conversation = Conversation::betweenUsers($reporter->id, $badActor->id);
        $conversation->messages()->create([
            'sender_id' => $badActor->id,
            'type' => 'text',
            'message' => 'Buy crypto guaranteed returns!',
        ]);

        UserBlock::create([
            'blocker_id' => $reporter->id,
            'blocked_id' => $badActor->id,
        ]);

        $report1 = UserReport::create([
            'reporter_id' => $reporter->id,
            'reported_user_id' => $badActor->id,
            'conversation_id' => $conversation->id,
            'reason' => 'scam',
            'details' => 'Sending phishing links.',
            'status' => UserReport::STATUS_PENDING,
        ]);

        UserReport::create([
            'reporter_id' => $reporter->id,
            'reported_user_id' => $badActor->id,
            'reason' => 'spam',
            'details' => 'Repeated unwanted messages.',
            'status' => UserReport::STATUS_DISMISSED,
        ]);

        $listResponse = $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/reports?status=pending&reason=scam&search=phishing')
            ->assertOk();

        $listResponse->assertJsonPath('summary.total_reports', 2)
            ->assertJsonPath('summary.pending_reports', 1)
            ->assertJsonPath('summary.dismissed_reports', 1)
            ->assertJsonPath('data.0.id', $report1->id)
            ->assertJsonPath('data.0.total_reports_against', 2)
            ->assertJsonPath('data.0.is_blocked_by_reporter', true)
            ->assertJsonPath('data.0.reporter.username', 'alice-reporter')
            ->assertJsonPath('data.0.reported_user.username', 'bob-spammer');

        $detailResponse = $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/reports/{$report1->id}")
            ->assertOk();

        $detailResponse->assertJsonPath('data.context_source', 'conversation')
            ->assertJsonPath('data.recent_messages.0.message', 'Buy crypto guaranteed returns!')
            ->assertJsonPath('data.recent_messages.0.is_reported_user', true);
    }

    public function test_admin_can_resolve_and_suspend_reported_user_save_note_and_delete(): void
    {
        $reporter = User::factory()->create(['first_name' => 'Sarah']);
        $offender = User::factory()->create(['first_name' => 'Spammer', 'is_suspended' => false]);
        $industry = Industry::create([
            'name' => 'Acme Health',
            'slug' => 'acme-health',
            'created_by' => $reporter->id,
        ]);
        $indConv = IndustryConversation::between($industry->id, $offender->id);
        $indConv->messages()->create([
            'sender_type' => 'user',
            'sender_id' => $offender->id,
            'type' => 'text',
            'message' => 'Abusive message',
        ]);

        $report = UserReport::create([
            'reporter_id' => $reporter->id,
            'reported_user_id' => $offender->id,
            'industry_conversation_id' => $indConv->id,
            'reason' => 'harassment',
            'details' => 'Hostile messages in company inbox.',
            'status' => UserReport::STATUS_PENDING,
        ]);

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/reports/{$report->id}")
            ->assertOk()
            ->assertJsonPath('data.context_source', 'industry_conversation')
            ->assertJsonPath('data.recent_messages.0.message', 'Abusive message');

        $this->actingAs($this->admin, 'api')
            ->patchJson("/api/admin/user-manage/reports/{$report->id}/status", [
                'status' => 'resolved',
                'admin_note' => 'Verified abusive message; account suspended.',
                'suspend_user' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.reported_user.is_suspended', true)
            ->assertJsonPath('data.reviewer.id', $this->admin->id);

        $offender->refresh();
        $this->assertTrue((bool) $offender->is_suspended);
        $this->assertNotNull($offender->suspended_at);

        $this->actingAs($this->admin, 'api')
            ->patchJson("/api/admin/user-manage/reports/{$report->id}/note", [
                'admin_note' => 'Updated moderation note',
            ])
            ->assertOk()
            ->assertJsonPath('data.admin_note', 'Updated moderation note');

        $this->actingAs($this->admin, 'api')
            ->deleteJson("/api/admin/user-manage/reports/{$report->id}")
            ->assertOk();

        // Archived, not erased: gone from the queue but kept for the audit trail.
        $this->assertSoftDeleted('user_reports', ['id' => $report->id]);
        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/reports?status=all')
            ->assertOk()
            ->assertJsonMissing(['id' => $report->id]);
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'admin.report.archived']);
    }

    public function test_open_queue_lists_undecided_reports_oldest_first(): void
    {
        $reporter = User::factory()->create();
        $reported = User::factory()->create();
        $make = fn (string $status) => UserReport::create([
            'reporter_id' => $reporter->id,
            'reported_user_id' => $reported->id,
            'reason' => 'spam',
            'status' => $status,
        ]);
        $first = $make(UserReport::STATUS_PENDING);
        $make(UserReport::STATUS_RESOLVED);
        $second = $make(UserReport::STATUS_REVIEWED);
        $make(UserReport::STATUS_DISMISSED);

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/reports?status=open&sort=oldest')
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('summary.open_reports', 2)
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.1.id', $second->id);

        // By default the newest report is on top, so new reports are easy to find.
        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/reports?status=open')
            ->assertOk()
            ->assertJsonPath('data.0.id', $second->id)
            ->assertJsonPath('data.1.id', $first->id);
    }

    public function test_removing_content_also_closes_other_open_reports_on_the_same_item(): void
    {
        $owner = User::factory()->create();
        $company = Industry::create(['name' => 'Shady Co', 'slug' => 'shady-co', 'created_by' => $owner->id, 'status' => 'active']);
        $report = fn (string $status) => UserReport::create([
            'reporter_id' => User::factory()->create()->id,
            'reported_user_id' => $owner->id,
            'reportable_type' => UserReport::TYPE_INDUSTRY,
            'reportable_id' => $company->id,
            'reason' => 'scam',
            'status' => $status,
        ]);
        $decided = $report(UserReport::STATUS_PENDING);
        $sibling = $report(UserReport::STATUS_REVIEWED);
        $alreadyDismissed = $report(UserReport::STATUS_DISMISSED);

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/reports/{$decided->id}")
            ->assertOk()
            ->assertJsonPath('data.open_related_reports', 1);

        $this->actingAs($this->admin, 'api')
            ->patchJson("/api/admin/user-manage/reports/{$decided->id}/status", [
                'status' => 'resolved',
                'moderation_action' => 'remove_content',
                'admin_note' => 'Fake company page',
            ])
            ->assertOk()
            ->assertJsonPath('related_resolved', 1);

        $this->assertSame('paused', $company->fresh()->status);
        $this->assertDatabaseHas('user_reports', [
            'id' => $sibling->id,
            'status' => UserReport::STATUS_RESOLVED,
            'moderation_action' => 'remove_content',
            'reviewed_by' => $this->admin->id,
        ]);
        $this->assertSame(UserReport::STATUS_DISMISSED, $alreadyDismissed->fresh()->status);
    }

    public function test_dismissing_a_report_leaves_other_reports_on_the_item_open(): void
    {
        $owner = User::factory()->create();
        $company = Industry::create(['name' => 'Fine Co', 'slug' => 'fine-co', 'created_by' => $owner->id, 'status' => 'active']);
        $make = fn () => UserReport::create([
            'reporter_id' => User::factory()->create()->id,
            'reported_user_id' => $owner->id,
            'reportable_type' => UserReport::TYPE_INDUSTRY,
            'reportable_id' => $company->id,
            'reason' => 'other',
            'status' => UserReport::STATUS_PENDING,
        ]);
        $dismissed = $make();
        $other = $make();

        $this->actingAs($this->admin, 'api')
            ->patchJson("/api/admin/user-manage/reports/{$dismissed->id}/status", ['status' => 'dismissed'])
            ->assertOk()
            ->assertJsonPath('related_resolved', 0);

        $this->assertSame(UserReport::STATUS_PENDING, $other->fresh()->status);
        $this->assertSame('active', $company->fresh()->status);
    }

    public function test_admin_cannot_suspend_another_admin_via_report_resolution(): void
    {
        $reporter = User::factory()->create();
        $otherAdmin = User::factory()->create();
        $otherAdmin->assignRole('admin');

        $report = UserReport::create([
            'reporter_id' => $reporter->id,
            'reported_user_id' => $otherAdmin->id,
            'reason' => 'other',
            'status' => UserReport::STATUS_PENDING,
        ]);

        $this->actingAs($this->admin, 'api')
            ->patchJson("/api/admin/user-manage/reports/{$report->id}/status", [
                'status' => 'resolved',
                'suspend_user' => true,
                'admin_note' => 'Abusive behaviour',
            ])
            ->assertForbidden();

        $otherAdmin->refresh();
        $this->assertFalse((bool) $otherAdmin->is_suspended);
    }

    public function test_open_report_cannot_be_archived_until_it_is_decided(): void
    {
        $report = UserReport::create([
            'reporter_id' => User::factory()->create()->id,
            'reported_user_id' => User::factory()->create()->id,
            'reason' => 'spam',
            'status' => UserReport::STATUS_PENDING,
        ]);

        $this->actingAs($this->admin, 'api')
            ->deleteJson("/api/admin/user-manage/reports/{$report->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('report');

        $this->assertNotSoftDeleted('user_reports', ['id' => $report->id]);
    }

    public function test_sanction_is_refused_on_a_report_that_was_already_decided(): void
    {
        $offender = User::factory()->create();
        $report = UserReport::create([
            'reporter_id' => User::factory()->create()->id,
            'reported_user_id' => $offender->id,
            'reason' => 'spam',
            'status' => UserReport::STATUS_DISMISSED,
        ]);

        $this->actingAs($this->admin, 'api')
            ->patchJson("/api/admin/user-manage/reports/{$report->id}/status", [
                'status' => 'resolved',
                'admin_note' => 'Suspending after all.',
                'suspend_user' => true,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->assertFalse((bool) $offender->refresh()->is_suspended);
        $this->assertSame(UserReport::STATUS_DISMISSED, $report->refresh()->status);
    }
}
