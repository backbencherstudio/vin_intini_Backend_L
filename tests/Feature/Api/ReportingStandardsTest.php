<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\IndustryJobPostStatus;
use App\Models\Comment;
use App\Models\Connection;
use App\Models\Education;
use App\Models\Industry;
use App\Models\IndustryJobPost;
use App\Models\Institution;
use App\Models\ModerationAppeal;
use App\Models\Post;
use App\Models\Reply;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\UserReport;
use App\Notifications\AccountStatusChangedNotification;
use App\Notifications\AppealDecidedNotification;
use App\Notifications\CommentModeratedNotification;
use App\Notifications\ContentModeratedNotification;
use App\Notifications\ReportOutcomeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Trust & Safety behaviour expected from an industry-standard reporting
 * system: reach (comments/replies), access control, abuse limits, closing
 * the loop with reporters and owners, appeals, and auditable suspensions.
 */
class ReportingStandardsTest extends TestCase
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

    /**
     * @param  array<string, mixed>  $payload
     */
    private function report(User $as, array $payload): TestResponse
    {
        return $this->actingAs($as, 'api')->postJson('/api/reports', $payload);
    }

    private function decide(UserReport|int $report, array $payload): TestResponse
    {
        $id = $report instanceof UserReport ? $report->id : $report;

        return $this->actingAs($this->admin, 'api')->patchJson("/api/admin/user-manage/reports/{$id}/status", $payload);
    }

    public function test_comments_and_replies_can_be_reported_and_taken_down(): void
    {
        Notification::fake();
        $post = Post::create(['user_id' => $this->admin->id, 'description' => 'Topic', 'visibility' => 'public']);
        $comment = Comment::create(['post_id' => $post->id, 'user_id' => $this->owner->id, 'comment' => 'You are an idiot']);
        $reply = Reply::create(['post_id' => $post->id, 'comment_id' => $comment->id, 'user_id' => $this->owner->id, 'reply' => 'Get lost']);

        $commentReportId = $this->report($this->reporter, ['reportable_type' => 'comment', 'reportable_id' => $comment->id, 'reason' => 'harassment'])
            ->assertCreated()
            ->json('data.report_id');
        $this->report($this->reporter, ['reportable_type' => 'reply', 'reportable_id' => $reply->id, 'reason' => 'harassment'])
            ->assertCreated();

        // Self-reporting a comment is refused like any other content.
        $this->report($this->owner, ['reportable_type' => 'comment', 'reportable_id' => $comment->id, 'reason' => 'spam'])
            ->assertStatus(422);

        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/reports/{$commentReportId}")
            ->assertOk()
            ->assertJsonPath('data.reported_user.id', $this->owner->id)
            ->assertJsonPath('data.target_preview.type', 'comment')
            ->assertJsonPath('data.target_preview.post_id', $post->id)
            ->assertJsonPath('data.target_preview.excerpt', 'You are an idiot');

        $this->decide($commentReportId, ['status' => 'resolved', 'moderation_action' => 'remove_content', 'admin_note' => 'Personal attack'])
            ->assertOk();

        // Comment and its replies are gone; the writer is told why and the reporter hears back.
        $this->assertDatabaseMissing('comments', ['id' => $comment->id]);
        Notification::assertSentTo($this->owner, CommentModeratedNotification::class, fn ($n): bool => $n->reason === 'Personal attack');
        Notification::assertSentTo(
            $this->reporter,
            ReportOutcomeNotification::class,
            fn (ReportOutcomeNotification $n): bool => $n->outcome === ReportOutcomeNotification::OUTCOME_ACTION_TAKEN,
        );
    }

    public function test_members_cannot_report_content_they_cannot_see(): void
    {
        $connectionsOnly = Post::create(['user_id' => $this->owner->id, 'description' => 'Friends only', 'visibility' => 'connections']);
        $industry = Industry::create(['name' => 'Labs', 'slug' => 'labs', 'created_by' => $this->owner->id, 'status' => 'active']);
        $draftJob = IndustryJobPost::create([
            'industry_id' => $industry->id,
            'created_by' => $this->owner->id,
            'job_title' => 'Draft',
            'job_description' => 'Not public yet',
            'work_mode' => 'remote',
            'employment_type' => 'full_time',
            'email' => 'jobs@test.com',
            'status' => IndustryJobPostStatus::DRAFT,
        ]);

        // Hidden items look exactly like missing ones, so IDs cannot be probed.
        $this->report($this->reporter, ['reportable_type' => 'post', 'reportable_id' => $connectionsOnly->id, 'reason' => 'spam'])
            ->assertNotFound();
        $this->report($this->reporter, ['reportable_type' => 'job', 'reportable_id' => $draftJob->id, 'reason' => 'scam'])
            ->assertNotFound();

        Connection::create(['sender_id' => $this->reporter->id, 'receiver_id' => $this->owner->id, 'status' => Connection::STATUS_ACCEPTED]);

        $this->report($this->reporter, ['reportable_type' => 'post', 'reportable_id' => $connectionsOnly->id, 'reason' => 'spam'])
            ->assertCreated();
    }

    public function test_other_requires_an_explanation(): void
    {
        $post = Post::create(['user_id' => $this->owner->id, 'description' => 'x', 'visibility' => 'public']);

        $this->report($this->reporter, ['reportable_type' => 'post', 'reportable_id' => $post->id, 'reason' => 'other'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('details');

        $this->report($this->reporter, ['reportable_type' => 'post', 'reportable_id' => $post->id, 'reason' => 'other', 'details' => 'Selling fake certificates'])
            ->assertCreated();
    }

    public function test_an_item_cannot_be_reported_again_right_after_a_decision(): void
    {
        Notification::fake();
        $post = Post::create(['user_id' => $this->owner->id, 'description' => 'x', 'visibility' => 'public']);
        $payload = ['reportable_type' => 'post', 'reportable_id' => $post->id, 'reason' => 'spam'];

        $reportId = $this->report($this->reporter, $payload)->assertCreated()->json('data.report_id');
        $this->decide($reportId, ['status' => 'dismissed'])->assertOk();

        $this->report($this->reporter, $payload)
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'You reported this recently and our team has already reviewed it. You can see the outcome in My reports.']);

        $this->travel(UserReport::REPORT_AGAIN_COOLDOWN_DAYS + 1)->days();
        $this->report($this->reporter, $payload)->assertCreated();
    }

    public function test_reporting_is_rate_limited(): void
    {
        $targets = User::factory()->count(6)->create();

        foreach ($targets->take(5) as $target) {
            $this->report($this->reporter, ['reportable_type' => 'user', 'reportable_id' => $target->id, 'reason' => 'spam'])->assertCreated();
        }

        $this->report($this->reporter, ['reportable_type' => 'user', 'reportable_id' => $targets->last()->id, 'reason' => 'spam'])
            ->assertStatus(429);
    }

    public function test_reporters_see_their_reports_without_moderator_notes(): void
    {
        Notification::fake();
        $post = Post::create(['user_id' => $this->owner->id, 'description' => 'Buy now', 'visibility' => 'public']);
        $other = Post::create(['user_id' => $this->owner->id, 'description' => 'Fine post', 'visibility' => 'public']);

        $removed = $this->report($this->reporter, ['reportable_type' => 'post', 'reportable_id' => $post->id, 'reason' => 'spam'])->json('data.report_id');
        $this->report($this->reporter, ['reportable_type' => 'post', 'reportable_id' => $other->id, 'reason' => 'misinformation'])->assertCreated();
        $this->decide($removed, ['status' => 'resolved', 'moderation_action' => 'remove_content', 'admin_note' => 'INTERNAL: repeat spammer']);

        $response = $this->actingAs($this->reporter, 'api')
            ->getJson('/api/my-reports')
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonPath('data.0.state', 'in_review')
            ->assertJsonPath('data.0.outcome', null)
            ->assertJsonPath('data.1.state', 'closed')
            ->assertJsonPath('data.1.outcome', 'action_taken');

        $this->assertStringNotContainsString('INTERNAL', $response->getContent());
        $this->actingAs($this->owner, 'api')->getJson('/api/my-reports')->assertJsonPath('pagination.total', 0);
    }

    public function test_reporters_are_told_the_right_outcome_for_each_decision(): void
    {
        Notification::fake();
        $outcomes = [];

        foreach (['dismissed' => null, 'resolved' => null, 'removed' => 'remove_content'] as $decision => $action) {
            $post = Post::create(['user_id' => $this->owner->id, 'description' => $decision, 'visibility' => 'public']);
            $reportId = $this->report($this->reporter, ['reportable_type' => 'post', 'reportable_id' => $post->id, 'reason' => 'spam'])->json('data.report_id');
            $this->decide($reportId, array_filter([
                'status' => $decision === 'dismissed' ? 'dismissed' : 'resolved',
                'moderation_action' => $action,
                'admin_note' => $action !== null ? 'Spam content' : null,
            ]))->assertOk();
            $outcomes[$reportId] = $decision;
        }

        $expected = ['dismissed' => 'no_violation', 'resolved' => 'resolved', 'removed' => 'action_taken'];
        foreach ($this->actingAs($this->reporter, 'api')->getJson('/api/my-reports')->json('data') as $row) {
            $this->assertSame($expected[$outcomes[$row['id']]], $row['outcome']);
        }
        Notification::assertSentToTimes($this->reporter, ReportOutcomeNotification::class, 3);
    }

    public function test_hiding_a_post_from_post_management_answers_every_reporter(): void
    {
        Notification::fake();
        $post = Post::create(['user_id' => $this->owner->id, 'description' => 'Bad', 'visibility' => 'public']);
        $secondReporter = $this->member();
        foreach ([$this->reporter, $secondReporter] as $reporter) {
            $this->report($reporter, ['reportable_type' => 'post', 'reportable_id' => $post->id, 'reason' => 'hate_speech'])->assertCreated();
        }

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/posts/{$post->id}/hide", ['reason' => 'Hate speech'])
            ->assertOk();

        Notification::assertSentTo($this->reporter, ReportOutcomeNotification::class);
        Notification::assertSentTo($secondReporter, ReportOutcomeNotification::class);
        $this->assertSame(0, UserReport::whereIn('status', UserReport::OPEN_STATUSES)->count());
    }

    public function test_pausing_a_reported_company_tells_its_owner(): void
    {
        Notification::fake();
        $company = Industry::create(['name' => 'Fake Pharma', 'slug' => 'fake-pharma', 'created_by' => $this->owner->id, 'status' => 'active']);
        $reportId = $this->report($this->reporter, ['reportable_type' => 'industry', 'reportable_id' => $company->id, 'reason' => 'scam'])
            ->assertCreated()
            ->json('data.report_id');

        $this->decide($reportId, ['status' => 'resolved', 'moderation_action' => 'remove_content', 'admin_note' => 'Unlicensed seller'])->assertOk();

        $this->assertSame('paused', $company->fresh()->status);
        Notification::assertSentTo(
            $this->owner,
            ContentModeratedNotification::class,
            fn (ContentModeratedNotification $n): bool => $n->contentType === 'company' && $n->reason === 'Unlicensed seller',
        );
    }

    public function test_open_queue_puts_harmful_reasons_first(): void
    {
        $make = fn (string $reason) => UserReport::create([
            'reporter_id' => $this->reporter->id,
            'reported_user_id' => $this->owner->id,
            'reason' => $reason,
            'status' => UserReport::STATUS_PENDING,
        ]);
        $spam = $make('spam');
        $harassment = $make('harassment');

        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/reports?status=open&sort=priority')
            ->assertOk()
            ->assertJsonPath('summary.high_priority_open', 1)
            ->assertJsonPath('data.0.id', $harassment->id)
            ->assertJsonPath('data.0.is_high_priority', true)
            ->assertJsonPath('data.1.id', $spam->id);
    }

    public function test_authors_can_appeal_a_hidden_post_once_and_admins_decide(): void
    {
        Notification::fake();
        $post = Post::create(['user_id' => $this->owner->id, 'description' => 'My research', 'visibility' => 'public']);
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/posts/{$post->id}/hide", ['reason' => 'Looks like spam'])->assertOk();

        $this->actingAs($this->reporter, 'api')
            ->postJson("/api/my-moderated-posts/{$post->id}/appeal", ['message' => 'This is not my post'])
            ->assertNotFound();
        $this->actingAs($this->owner, 'api')
            ->postJson("/api/my-moderated-posts/{$post->id}/appeal", ['message' => 'short'])
            ->assertStatus(422);

        $this->actingAs($this->owner, 'api')
            ->postJson("/api/my-moderated-posts/{$post->id}/appeal", ['message' => 'This is peer-reviewed research, not spam.'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending');
        $this->actingAs($this->owner, 'api')
            ->postJson("/api/my-moderated-posts/{$post->id}/appeal", ['message' => 'Please look again at this one.'])
            ->assertStatus(422);
        $this->actingAs($this->owner, 'api')
            ->getJson('/api/my-moderated-posts')
            ->assertJsonPath('data.0.appeal.status', 'pending');

        $appeal = ModerationAppeal::firstOrFail();
        $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/appeals')
            ->assertOk()
            ->assertJsonPath('summary.pending', 1)
            ->assertJsonPath('data.0.post.hidden_reason', 'Looks like spam');

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/appeals/{$appeal->id}/decide", ['decision' => 'approve', 'note' => 'Valid research'])
            ->assertOk();

        $this->assertFalse(Post::withModerated()->find($post->id)->isHidden());
        Notification::assertSentTo($this->owner, AppealDecidedNotification::class, fn ($n): bool => $n->approved);
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'admin.appeal.decided']);

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/appeals/{$appeal->id}/decide", ['decision' => 'reject', 'note' => 'Changed my mind'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'This appeal has already been decided.');
    }

    public function test_rejected_appeal_keeps_the_post_hidden(): void
    {
        Notification::fake();
        $post = Post::create(['user_id' => $this->owner->id, 'description' => 'Spam', 'visibility' => 'public']);
        $this->actingAs($this->admin, 'api')->postJson("/api/admin/posts/{$post->id}/hide", ['reason' => 'Spam'])->assertOk();
        $this->actingAs($this->owner, 'api')
            ->postJson("/api/my-moderated-posts/{$post->id}/appeal", ['message' => 'Please restore my post now.'])
            ->assertCreated();

        $appealId = ModerationAppeal::firstOrFail()->id;

        // The member must be told why the post stays hidden.
        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/appeals/{$appealId}/decide", ['decision' => 'reject'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('note');

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/appeals/{$appealId}/decide", ['decision' => 'reject', 'note' => 'Still spam'])
            ->assertOk();

        $this->assertTrue(Post::withModerated()->find($post->id)->isHidden());
        Notification::assertSentTo($this->owner, AppealDecidedNotification::class, fn ($n): bool => ! $n->approved && $n->note === 'Still spam');
    }

    public function test_suspension_records_a_reason_emails_the_member_and_is_audited(): void
    {
        Notification::fake();

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/users/{$this->owner->id}/toggle-suspend", ['is_suspended' => true, 'reason' => 'Fraudulent listings'])
            ->assertOk()
            ->assertJsonPath('data.suspension_reason', 'Fraudulent listings');

        $this->owner->refresh();
        $this->assertTrue($this->owner->is_suspended);
        $this->assertSame('Fraudulent listings', $this->owner->suspension_reason);
        Notification::assertSentTo($this->owner, AccountStatusChangedNotification::class, fn ($n): bool => $n->suspended && $n->reason === 'Fraudulent listings');
        $this->assertDatabaseHas('security_audit_logs', ['event' => 'admin.user.suspended', 'user_id' => $this->admin->id]);

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/user-manage/users/{$this->owner->id}/toggle-suspend", ['is_suspended' => false])
            ->assertOk();

        $this->owner->refresh();
        $this->assertFalse($this->owner->is_suspended);
        $this->assertNull($this->owner->suspension_reason);
        Notification::assertSentTo($this->owner, AccountStatusChangedNotification::class, fn ($n): bool => ! $n->suspended);
    }
}
