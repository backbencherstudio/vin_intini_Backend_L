<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\IndustryJobPostStatus;
use App\Events\UserBlockUpdated;
use App\Http\Middleware\ThrottleRequestsPerRoute;
use App\Models\Conversation;
use App\Models\Education;
use App\Models\Industry;
use App\Models\IndustryCategory;
use App\Models\IndustryConversation;
use App\Models\IndustryJobPost;
use App\Models\IndustryProduct;
use App\Models\IndustrySections;
use App\Models\Institution;
use App\Models\Post;
use App\Models\Publication;
use App\Models\SecurityAuditLog;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\UserReport;
use App\Notifications\AccountStatusChangedNotification;
use App\Notifications\ContentModeratedNotification;
use App\Notifications\JobRejectedNotification;
use App\Notifications\PostModeratedNotification;
use App\Notifications\ReportOutcomeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class UnifiedReportingTest extends TestCase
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

        $this->admin = $this->makeCompletedUser('admin', 'Super', 'Admin');
        $this->reporter = $this->makeCompletedUser('user', 'Alice', 'Reporter');
        $this->owner = $this->makeCompletedUser('user', 'Bob', 'Creator');
    }

    private function makeCompletedUser(string $roleName, string $firstName, string $lastName): User
    {
        $user = User::factory()->create([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'is_verified' => true,
            'profile_image' => 'profile_photos/test.jpg',
        ]);
        $user->assignRole($roleName);

        UserProfile::create([
            'user_id' => $user->id,
            'interests' => ['Neuroscience'],
            'about' => 'Profile bio',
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

    public function test_users_can_report_all_entity_types_and_duplicate_or_self_reports_are_blocked(): void
    {
        Event::fake([UserBlockUpdated::class]);
        // This test files many reports from one account; the limit has its own test.
        $this->withoutMiddleware(ThrottleRequestsPerRoute::class);

        $industry = Industry::create([
            'name' => 'NeuroTech Labs',
            'slug' => 'neurotech-labs',
            'industry' => 'biotechnology',
            'created_by' => $this->owner->id,
            'status' => 'active',
        ]);

        $post = Post::create([
            'user_id' => $this->owner->id,
            'description' => 'Misleading claim about miracle cure',
            'visibility' => 'public',
        ]);

        $job = IndustryJobPost::create([
            'industry_id' => $industry->id,
            'created_by' => $this->owner->id,
            'job_title' => 'Fake Remote Recruiter',
            'job_description' => 'Pay upfront training fee',
            'work_mode' => 'remote',
            'employment_type' => 'full_time',
            'email' => 'jobs@neurotech.test',
            'status' => IndustryJobPostStatus::PUBLISHED,
        ]);

        $section = IndustrySections::create([
            'name' => 'Equipment',
            'network_type' => 'psychology',
            'industry_type' => 'biotechnology',
        ]);
        $category = IndustryCategory::create([
            'section_id' => $section->id,
            'category_name' => 'Scanners',
        ]);

        $product = IndustryProduct::create([
            'creator_id' => $this->owner->id,
            'industry_id' => $industry->id,
            'network_type' => 'psychology',
            'industry_type' => 'biotechnology',
            'section_id' => $section->id,
            'category_id' => $category->id,
            'product_name' => 'Suspicious Device',
            'slug' => 'suspicious-device',
            'description' => 'Unverified hardware claim',
            'status' => 'active',
        ]);

        $publication = Publication::create([
            'creator_id' => $this->owner->id,
            'industry_id' => $industry->id,
            'network_type' => 'neuroscience',
            'publication_type' => 'professional',
            'title' => 'Plagiarized Study Paper',
            'slug' => 'plagiarized-study-paper',
            'authors' => ['Dr. Jane Doe', 'Dr. Bob Creator'],
            'abstract' => 'Copied content',
            'website_url' => 'https://example.com/paper',
            'status' => 'active',
        ]);

        $conversation = Conversation::betweenUsers($this->reporter->id, $this->owner->id);
        $directMessage = $conversation->messages()->create([
            'sender_id' => $this->owner->id,
            'type' => 'text',
            'message' => 'Send wire transfer now',
        ]);

        $indConv = IndustryConversation::between($industry->id, $this->reporter->id);
        $indMessage = $indConv->messages()->create([
            'sender_type' => 'industry',
            // sender_id references users: company replies are sent by the company owner's account.
            'sender_id' => $this->owner->id,
            'type' => 'text',
            'message' => 'Offensive company reply',
        ]);

        // Report Post
        $this->actingAs($this->reporter, 'api')
            ->postJson('/api/reports', [
                'reportable_type' => 'post',
                'reportable_id' => $post->id,
                'reason' => 'misinformation',
                'details' => 'False health claims',
            ])
            ->assertCreated()
            ->assertJsonPath('data.reportable_type', 'post')
            ->assertJsonPath('data.reportable_id', $post->id);

        // Duplicate active report on same post must fail cleanly
        $this->actingAs($this->reporter, 'api')
            ->postJson('/api/reports', [
                'reportable_type' => 'post',
                'reportable_id' => $post->id,
                'reason' => 'spam',
            ])
            ->assertUnprocessable();

        // Self-reporting own post must fail cleanly
        $this->actingAs($this->owner, 'api')
            ->postJson('/api/reports', [
                'reportable_type' => 'post',
                'reportable_id' => $post->id,
                'reason' => 'spam',
            ])
            ->assertUnprocessable();

        // Report Job, Product (using public product_id), Publication (using public publication_id), Industry, Message, Industry Message, Profile
        $this->actingAs($this->reporter, 'api')
            ->postJson('/api/reports', [
                'reportable_type' => 'job',
                'reportable_id' => $job->id,
                'reason' => 'scam',
            ])
            ->assertCreated();

        $this->actingAs($this->reporter, 'api')
            ->postJson('/api/reports', [
                'reportable_type' => 'product',
                'reportable_id' => $product->product_id,
                'reason' => 'scam',
            ])
            ->assertCreated()
            ->assertJsonPath('data.reportable_id', $product->id);

        $this->actingAs($this->reporter, 'api')
            ->postJson('/api/reports', [
                'reportable_type' => 'publication',
                'reportable_id' => $publication->publication_id,
                'reason' => 'copyright',
            ])
            ->assertCreated()
            ->assertJsonPath('data.reportable_id', $publication->id);

        $this->actingAs($this->reporter, 'api')
            ->postJson('/api/reports', [
                'reportable_type' => 'industry',
                'reportable_id' => $industry->id,
                'reason' => 'impersonation',
            ])
            ->assertCreated();

        $this->actingAs($this->reporter, 'api')
            ->postJson('/api/reports', [
                'reportable_type' => 'message',
                'reportable_id' => $directMessage->id,
                'reason' => 'scam',
            ])
            ->assertCreated();

        $this->actingAs($this->reporter, 'api')
            ->postJson('/api/reports', [
                'reportable_type' => 'industry_message',
                'reportable_id' => $indMessage->id,
                'reason' => 'harassment',
            ])
            ->assertCreated();

        // Unauthorized third party cannot report a private direct message
        $outsider = $this->makeCompletedUser('user', 'Eve', 'Outsider');
        $this->actingAs($outsider, 'api')
            ->postJson('/api/reports', [
                'reportable_type' => 'message',
                'reportable_id' => $directMessage->id,
                'reason' => 'spam',
            ])
            ->assertForbidden();

        // Profile report with also_block triggers block event
        $this->actingAs($this->reporter, 'api')
            ->postJson('/api/reports', [
                'reportable_type' => 'user',
                'reportable_id' => $this->owner->id,
                'reason' => 'harassment',
                'also_block' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.blocked', true);

        Event::assertDispatched(UserBlockUpdated::class);

        // Verify Admin index filtering + summary counts by type
        $adminList = $this->actingAs($this->admin, 'api')
            ->getJson('/api/admin/user-manage/reports?reportable_type=job')
            ->assertOk();

        $adminList->assertJsonPath('summary.total_reports', 8)
            ->assertJsonPath('summary.by_type.post', 1)
            ->assertJsonPath('summary.by_type.job', 1)
            ->assertJsonPath('summary.by_type.product', 1)
            ->assertJsonPath('summary.by_type.publication', 1)
            ->assertJsonPath('summary.by_type.industry', 1)
            ->assertJsonPath('summary.by_type.message', 1)
            ->assertJsonPath('summary.by_type.industry_message', 1)
            ->assertJsonPath('summary.by_type.user', 1)
            ->assertJsonPath('data.0.reportable_type', 'job')
            ->assertJsonPath('data.0.target_preview.title', 'Fake Remote Recruiter');
    }

    public function test_admin_can_takedown_post_job_product_publication_and_message_from_report_queue(): void
    {
        Notification::fake();

        $industry = Industry::create([
            'name' => 'Moderation Target Co',
            'slug' => 'moderation-target-co',
            'industry' => 'biotechnology',
            'created_by' => $this->owner->id,
            'status' => 'active',
        ]);

        $post = Post::create([
            'user_id' => $this->owner->id,
            'description' => 'Spam post',
            'visibility' => 'public',
        ]);

        $job = IndustryJobPost::create([
            'industry_id' => $industry->id,
            'created_by' => $this->owner->id,
            'job_title' => 'Scam Job',
            'job_description' => 'Scam description',
            'work_mode' => 'remote',
            'employment_type' => 'full_time',
            'email' => 'scam@test.com',
            'status' => IndustryJobPostStatus::PUBLISHED,
        ]);

        $publication = Publication::create([
            'creator_id' => $this->owner->id,
            'industry_id' => $industry->id,
            'network_type' => 'neuroscience',
            'publication_type' => 'professional',
            'title' => 'Infringing Paper',
            'slug' => 'infringing-paper',
            'abstract' => 'Abstract text',
            'website_url' => 'https://example.com/infringing',
            'status' => 'active',
        ]);

        $conversation = Conversation::betweenUsers($this->reporter->id, $this->owner->id);
        $message = $conversation->messages()->create([
            'sender_id' => $this->owner->id,
            'type' => 'text',
            'message' => 'Offensive DM content',
        ]);

        $postReport = UserReport::create([
            'reporter_id' => $this->reporter->id,
            'reported_user_id' => $this->owner->id,
            'reportable_type' => 'post',
            'reportable_id' => $post->id,
            'reason' => 'spam',
            'status' => UserReport::STATUS_PENDING,
        ]);

        $jobReport = UserReport::create([
            'reporter_id' => $this->reporter->id,
            'reported_user_id' => $this->owner->id,
            'reportable_type' => 'job',
            'reportable_id' => $job->id,
            'reason' => 'scam',
            'status' => UserReport::STATUS_PENDING,
        ]);

        $pubReport = UserReport::create([
            'reporter_id' => $this->reporter->id,
            'reported_user_id' => $this->owner->id,
            'reportable_type' => 'publication',
            'reportable_id' => $publication->id,
            'reason' => 'copyright',
            'status' => UserReport::STATUS_PENDING,
        ]);

        $msgReport = UserReport::create([
            'reporter_id' => $this->reporter->id,
            'reported_user_id' => $this->owner->id,
            'reportable_type' => 'message',
            'reportable_id' => $message->id,
            'conversation_id' => $conversation->id,
            'reason' => 'harassment',
            'status' => UserReport::STATUS_PENDING,
        ]);

        // Message report detail highlights the exact flagged message
        $this->actingAs($this->admin, 'api')
            ->getJson("/api/admin/user-manage/reports/{$msgReport->id}")
            ->assertOk()
            ->assertJsonPath('data.recent_messages.0.is_reported_message', true)
            ->assertJsonPath('data.recent_messages.0.message', 'Offensive DM content');

        // Takedown post
        $this->actingAs($this->admin, 'api')
            ->patchJson("/api/admin/user-manage/reports/{$postReport->id}/status", [
                'status' => 'resolved',
                'moderation_action' => 'remove_content',
                'admin_note' => 'Spam post removed',
            ])
            ->assertOk()
            ->assertJsonPath('data.moderation_action', 'remove_content');
        // Hidden (reversible, appealable), never hard-deleted with its comments.
        $post = Post::withModerated()->find($post->id);
        $this->assertNotNull($post);
        $this->assertTrue($post->isHidden());
        $this->assertSame('Spam post removed', $post->hidden_reason);
        Notification::assertSentTo($this->owner, PostModeratedNotification::class);

        // Takedown job -> REJECTED
        $this->actingAs($this->admin, 'api')
            ->patchJson("/api/admin/user-manage/reports/{$jobReport->id}/status", [
                'status' => 'resolved',
                'moderation_action' => 'remove_content',
                'admin_note' => 'Scam recruitment listing',
            ])
            ->assertOk()
            ->assertJsonPath('data.target_preview.status', 'rejected');
        $job->refresh();
        $this->assertSame(IndustryJobPostStatus::REJECTED, $job->status);
        Notification::assertSentTo($this->owner, JobRejectedNotification::class);

        // Takedown publication -> soft-deleted & inactive
        $this->actingAs($this->admin, 'api')
            ->patchJson("/api/admin/user-manage/reports/{$pubReport->id}/status", [
                'status' => 'resolved',
                'moderation_action' => 'remove_content',
                'admin_note' => 'Plagiarised publication',
            ])
            ->assertOk();
        $publication = Publication::withTrashed()->find($publication->id);
        $this->assertNotNull($publication);
        $this->assertTrue($publication->trashed());
        $this->assertSame('inactive', $publication->status);
        Notification::assertSentTo(
            $this->owner,
            ContentModeratedNotification::class,
            fn (ContentModeratedNotification $n): bool => $n->contentType === 'publication',
        );

        // Takedown message & suspend owner together
        $this->actingAs($this->admin, 'api')
            ->patchJson("/api/admin/user-manage/reports/{$msgReport->id}/status", [
                'status' => 'resolved',
                'moderation_action' => 'remove_content_and_suspend_owner',
                'admin_note' => 'Removed message and suspended offender.',
            ])
            ->assertOk()
            ->assertJsonPath('data.reported_user.is_suspended', true);
        $this->assertSoftDeleted('messages', ['id' => $message->id]);
        $this->owner->refresh();
        $this->assertTrue((bool) $this->owner->is_suspended);
        $this->assertSame('Removed message and suspended offender.', $this->owner->suspension_reason);
        Notification::assertSentTo($this->owner, AccountStatusChangedNotification::class, fn ($n): bool => $n->suspended);

        // Every reporter hears back, and every decision is in the audit trail.
        Notification::assertSentToTimes($this->reporter, ReportOutcomeNotification::class, 4);
        $this->assertSame(4, SecurityAuditLog::where('event', 'admin.report.decided')->count());
    }
}
