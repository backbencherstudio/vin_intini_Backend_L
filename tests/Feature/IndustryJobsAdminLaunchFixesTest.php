<?php

use App\Enums\IndustryJobPostStatus;
use App\Enums\PlanType;
use App\Models\Industry;
use App\Models\IndustryJobApplication;
use App\Models\IndustryJobPost;
use App\Models\IndustryProduct;
use App\Models\IndustryProfileView;
use App\Models\Plan;
use App\Models\Publication;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserProfile;
use App\Notifications\JobApplicationReceivedNotification;
use App\Notifications\JobApplicationStatusUpdatedNotification;
use App\Services\Job\JobApplicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->userRole = Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
    $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);

    $this->admin = User::factory()->create(['is_verified' => true]);
    $this->admin->assignRole([$this->userRole, $adminRole]);

    $this->owner = User::factory()->create(['is_verified' => true]);
    $this->owner->assignRole($this->userRole);
    UserProfile::create(['user_id' => $this->owner->id]);

    $this->member = User::factory()->create(['is_verified' => true]);
    $this->member->assignRole($this->userRole);
    UserProfile::create(['user_id' => $this->member->id]);

    $this->industry = Industry::create([
        'created_by' => $this->owner->id,
        'name' => 'Launch Fix Labs',
        'slug' => 'launch-fix-labs',
        'status' => 'approved',
    ]);

    $this->makeJob = function (array $overrides = []): IndustryJobPost {
        return IndustryJobPost::create(array_merge([
            'industry_id' => $this->industry->id,
            'created_by' => $this->owner->id,
            'job_title' => 'Research Associate',
            'slug' => 'research-associate-'.uniqid(),
            'job_description' => 'Run experiments.',
            'work_mode' => 'remote',
            'employment_type' => 'full-time',
            'email' => 'jobs@launchfix.test',
            'status' => IndustryJobPostStatus::PUBLISHED->value,
        ], $overrides));
    };

    $this->makeApplication = function (IndustryJobPost $job, User $applicant): IndustryJobApplication {
        return IndustryJobApplication::create([
            'job_id' => $job->id,
            'applicant_id' => $applicant->id,
            'full_name' => 'Applicant Name',
            'email' => 'applicant@example.com',
            'resume_path' => 'resumes/industry_jobs/cv.pdf',
            'status' => 'pending',
        ]);
    };
});

test('admin applicant status update notifies the applicant without failing', function (): void {
    Notification::fake();

    $job = ($this->makeJob)();
    $application = ($this->makeApplication)($job, $this->member);

    $this->actingAs($this->admin, 'api')
        ->patchJson("/api/admin/jobs/{$job->id}/applicants/{$application->id}/status", ['status' => 'shortlisted'])
        ->assertOk()
        ->assertJsonPath('data.status', 'shortlisted');

    Notification::assertSentTo($this->member, JobApplicationStatusUpdatedNotification::class);
});

test('admin delete archives a job that has applications and deletes one without', function (): void {
    $withApplications = ($this->makeJob)();
    ($this->makeApplication)($withApplications, $this->member);
    $withoutApplications = ($this->makeJob)();

    $this->actingAs($this->admin, 'api')
        ->deleteJson("/api/admin/jobs/{$withApplications->id}/delete")
        ->assertOk();

    $this->actingAs($this->admin, 'api')
        ->deleteJson("/api/admin/jobs/{$withoutApplications->id}/delete")
        ->assertOk();

    expect($withApplications->fresh()?->status)->toBe(IndustryJobPostStatus::ARCHIVE)
        ->and(IndustryJobApplication::where('job_id', $withApplications->id)->count())->toBe(1)
        ->and(IndustryJobPost::find($withoutApplications->id))->toBeNull();
});

test('a job stays open for the whole deadline day', function (): void {
    $this->travelTo(now()->setTime(15, 0));

    $job = ($this->makeJob)(['announcement_end_date' => today()->toDateString()]);

    expect($job->fresh()->isExpired())->toBeFalse();

    $this->actingAs($this->member, 'api')
        ->getJson("/api/industry/job-post/{$job->id}")
        ->assertOk();

    expect($job->fresh()->status)->toBe(IndustryJobPostStatus::PUBLISHED);

    $this->travelTo(now()->addDay());

    expect($job->fresh()->isExpired())->toBeTrue();
});

test('new applications notify the company owner instead of the admin who posted the job', function (): void {
    Notification::fake();
    Storage::fake('public');

    $job = ($this->makeJob)(['created_by' => $this->admin->id]);

    app(JobApplicationService::class)->apply($this->member, $job, [
        'application_type' => 'custom',
        'full_name' => 'Applicant Name',
        'email' => 'applicant@example.com',
    ], [UploadedFile::fake()->create('cv.pdf', 20, 'application/pdf')]);

    Notification::assertSentTo($this->owner, JobApplicationReceivedNotification::class);
    Notification::assertNotSentTo($this->admin, JobApplicationReceivedNotification::class);
});

test('generated public ids keep the numeric prefix unambiguous', function (): void {
    // The suffix always starts with a letter, so "1" + suffix can never equal "12" + suffix.
    foreach (range(1, 50) as $ignored) {
        expect(IndustryJobPost::generateUniqueJobId(1))->toMatch('/^1[A-HJ-NP-Z][2-9A-HJ-NP-Z]{4}$/')
            ->and(IndustryProduct::generateUniqueProductId(12))->toMatch('/^12[A-HJ-NP-Z][2-9A-HJ-NP-Z]{3}$/')
            ->and(IndustryJobApplication::generateUniqueApplicationId(1234))->toMatch('/^1234[A-HJ-NP-Z][2-9A-HJ-NP-Z]{2}$/');
    }
});

test('company profile publications tab lists live publications', function (): void {
    Publication::factory()->professional($this->industry, $this->owner)->create(['status' => Publication::STATUS_PUBLISHED]);
    Publication::factory()->professional($this->industry, $this->owner)->create(['status' => Publication::STATUS_DRAFT]);

    $this->actingAs($this->member, 'api')
        ->getJson("/api/industry/{$this->industry->id}/publications")
        ->assertOk()
        ->assertJsonPath('total', 1);
});

test('admin publication for an industry requires industry_id and is owned by the company owner', function (): void {
    $payload = [
        'title' => 'Admin Posted Study',
        'network_type' => 'neuroscience',
        'publication_type' => Publication::TYPE_PROFESSIONAL,
        'abstract' => 'A study abstract.',
        'owner_type' => 'industry',
    ];

    $this->actingAs($this->admin, 'api')
        ->postJson('/api/admin/publications', $payload)
        ->assertStatus(422)
        ->assertJsonValidationErrors('industry_id');

    $this->actingAs($this->admin, 'api')
        ->postJson('/api/admin/publications', [...$payload, 'industry_id' => $this->industry->id])
        ->assertCreated();

    expect(Publication::where('title', 'Admin Posted Study')->value('creator_id'))->toBe($this->owner->id);
});

test('company profile views skip the owner and count each viewer once per day', function (): void {
    $this->actingAs($this->owner, 'api')->getJson("/api/industry/show/{$this->industry->id}")->assertOk();
    $this->actingAs($this->member, 'api')->getJson("/api/industry/show/{$this->industry->id}")->assertOk();
    $this->actingAs($this->member, 'api')->getJson("/api/industry/show/{$this->industry->id}")->assertOk();

    expect(IndustryProfileView::where('industry_id', $this->industry->id)->count())->toBe(1)
        ->and((int) $this->industry->fresh()->views_count)->toBe(1);

    $this->travelTo(now()->addDay());
    $this->actingAs($this->member, 'api')->getJson("/api/industry/show/{$this->industry->id}")->assertOk();

    expect(IndustryProfileView::where('industry_id', $this->industry->id)->count())->toBe(2);
});

test('editing a paused job keeps it paused even when the form sends status published', function (): void {
    Subscription::create([
        'user_id' => $this->owner->id,
        'plan_id' => Plan::create([
            'name' => 'Pro Industry Plan',
            'plan_type' => PlanType::INDUSTRY->value,
            'status' => 'active',
            'billing_rate' => 99.99,
            'billing_cycle' => 'monthly',
            'features' => ['post_unlimited_jobs'],
        ])->id,
        'status' => 'active',
        'ends_at' => now()->addMonth(),
    ]);

    $job = ($this->makeJob)(['status' => IndustryJobPostStatus::PAUSED->value]);

    $this->actingAs($this->owner, 'api')
        ->putJson("/api/industry/job-post/{$job->id}/update", [
            'job_title' => 'Edited Research Associate',
            'position' => 'Researcher',
            'category' => 'Research',
            'job_description' => 'Research description.',
            'work_mode' => 'remote',
            'employment_type' => 'full_time',
            'employment_offering' => 'biotech_industry',
            'network_type' => 'neuroscience',
            'email' => 'hr@launchfix.test',
            'phone_number' => '+15551234567',
            'salary_type' => 'Yearly',
            'salary_min' => 90000,
            'salary_max' => 110000,
            'information_confirmed' => true,
            'status' => 'published',
        ])
        ->assertOk()
        ->assertJsonPath('success', true);

    expect($job->fresh())
        ->job_title->toBe('Edited Research Associate')
        ->status->toBe(IndustryJobPostStatus::PAUSED);
});
