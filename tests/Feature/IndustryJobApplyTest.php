<?php

namespace Tests\Feature;

use App\Enums\IndustryJobPostStatus;
use App\Jobs\CleanupUserFiles;
use App\Models\Education;
use App\Models\Industry;
use App\Models\IndustryJobApplication;
use App\Models\IndustryJobPost;
use App\Models\Institution;
use App\Models\Plan;
use App\Models\Skill;
use App\Models\State;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserProfile;
use App\Notifications\JobApplicationReceivedNotification;
use App\Notifications\JobApplicationStatusUpdatedNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class IndustryJobApplyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');
    }

    private function createPremiumApplicant(): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::firstOrCreate([
            'name' => 'user',
            'guard_name' => 'api',
        ]);

        $user = User::factory()->create([
            'first_name' => 'Sheikh Muhammad',
            'last_name' => 'Ashik',
            'title' => 'UI/UX Designer',
            'email' => 'ashik@example.com',
            'mobile' => '+8801234567890',
            'is_verified' => true,
            'profile_image' => 'profile_photos/test.jpg',
        ]);
        $user->assignRole($role);

        UserProfile::create([
            'user_id' => $user->id,
            'interests' => ['Neuroscience'],
            'about' => 'Test bio',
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

        $plan = Plan::create([
            'name' => 'Premium Plan',
            'plan_type' => 'premium',
            'status' => 'active',
            'billing_rate' => 19.99,
            'billing_cycle' => 'monthly',
            'features' => ['unlimited_job_applications'],
        ]);

        Subscription::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'status' => 'active',
        ]);

        return $user;
    }

    private function createJobPost(): IndustryJobPost
    {
        $creator = User::factory()->create(['is_verified' => true]);

        $industry = Industry::create([
            'created_by' => $creator->id,
            'name' => 'Betopia Group',
            'slug' => 'betopia-group',
            'status' => 'approved',
        ]);

        return IndustryJobPost::create([
            'job_id' => 'JOB-200',
            'industry_id' => $industry->id,
            'created_by' => $creator->id,
            'job_title' => 'Product Designer',
            'slug' => 'product-designer-job-200',
            'job_description' => 'Design great products.',
            'work_mode' => 'remote',
            'employment_type' => 'full-time',
            'email' => 'jobs@betopia.com',
            'status' => IndustryJobPostStatus::PUBLISHED->value,
        ]);
    }

    /** Turns the applicant's Premium plan into an Industry Pro plan. */
    private function makeIndustryPro(User $user): void
    {
        $user->subscriptions()->first()->plan->update(['plan_type' => 'industry', 'name' => 'Industry Pro']);
    }

    private function applyPayload(): array
    {
        return [
            'application_type' => 'custom',
            'full_name' => 'Industry Applicant',
            'email' => 'industry@example.com',
            'resume' => UploadedFile::fake()->create('resume.pdf', 100, 'application/pdf'),
        ];
    }

    public function test_industry_pro_member_can_apply_to_another_companys_job(): void
    {
        Notification::fake();
        $applicant = $this->createPremiumApplicant();
        $this->makeIndustryPro($applicant);
        $jobPost = $this->createJobPost();

        $this->actingAs($applicant, 'api')
            ->postJson("/api/industry/job-post/{$jobPost->id}/apply", $this->applyPayload())
            ->assertCreated();

        Notification::assertSentTo($jobPost->industry->creator, JobApplicationReceivedNotification::class);
    }

    public function test_industry_pro_member_applying_to_their_own_companys_job_follows_the_same_rules_as_everyone(): void
    {
        Notification::fake();
        $owner = $this->createPremiumApplicant();
        $this->makeIndustryPro($owner);
        $jobPost = $this->createJobPost();
        $jobPost->industry->update(['created_by' => $owner->id]);
        $jobPost->update(['created_by' => $owner->id]);

        $this->actingAs($owner, 'api')
            ->postJson("/api/industry/job-post/{$jobPost->id}/apply", $this->applyPayload())
            ->assertCreated();

        // As the company owner they receive the new-application notification, as for anyone's.
        Notification::assertSentTo($owner, JobApplicationReceivedNotification::class);

        $application = IndustryJobApplication::where('applicant_id', $owner->id)->firstOrFail();

        // Opening it from the company side marks it as in review and tells the applicant.
        $this->actingAs($owner, 'api')->getJson("/api/industry/job-applications/{$application->id}")->assertOk();
        $fresh = $application->fresh();
        $this->assertSame('reviewing', $fresh->status->value ?? $fresh->status);
        Notification::assertSentToTimes($owner, JobApplicationStatusUpdatedNotification::class, 1);

        // A status change they make themselves is notified to them as the applicant.
        $this->actingAs($owner, 'api')
            ->patchJson("/api/industry/job-application/{$application->id}/status", ['status' => 'shortlisted'])
            ->assertOk();
        Notification::assertSentToTimes($owner, JobApplicationStatusUpdatedNotification::class, 2);

        // Applying twice is still refused.
        $this->actingAs($owner, 'api')
            ->postJson("/api/industry/job-post/{$jobPost->id}/apply", $this->applyPayload())
            ->assertStatus(422);
    }

    public function test_a_company_owner_reviewing_someone_elses_application_still_notifies_the_applicant(): void
    {
        Notification::fake();
        $applicant = $this->createPremiumApplicant();
        $jobPost = $this->createJobPost();

        $this->actingAs($applicant, 'api')
            ->postJson("/api/industry/job-post/{$jobPost->id}/apply", $this->applyPayload())
            ->assertCreated();
        $application = IndustryJobApplication::where('applicant_id', $applicant->id)->firstOrFail();

        $owner = $jobPost->industry->creator;
        $owner->assignRole(Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']));
        UserProfile::create(['user_id' => $owner->id, 'country' => 'United States']);

        $this->actingAs($owner, 'api')
            ->getJson("/api/industry/job-applications/{$application->id}")
            ->assertOk();

        $this->assertSame('reviewing', $application->fresh()->status->value ?? $application->fresh()->status);
        Notification::assertSentTo($applicant, JobApplicationStatusUpdatedNotification::class);
    }

    public function test_the_company_sees_who_each_applicant_is_with_their_verified_badge(): void
    {
        Notification::fake();
        $applicant = $this->createPremiumApplicant();
        $jobPost = $this->createJobPost();

        $this->actingAs($applicant, 'api')
            ->postJson("/api/industry/job-post/{$jobPost->id}/apply", $this->applyPayload())
            ->assertCreated();
        $application = IndustryJobApplication::where('applicant_id', $applicant->id)->firstOrFail();

        $owner = $jobPost->industry->creator;
        $owner->assignRole(Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']));
        UserProfile::create(['user_id' => $owner->id, 'country' => 'United States']);

        // The applicants list links each row to the member's profile and shows their badge.
        $this->actingAs($owner, 'api')
            ->getJson("/api/industry/job-post/{$jobPost->id}/applicants")
            ->assertOk()
            ->assertJsonPath('data.0.applicant_id', $applicant->id)
            ->assertJsonPath('data.0.applicant_username', $applicant->username)
            ->assertJsonPath('data.0.has_verified_badge', $applicant->hasVerifiedBadge());

        $this->actingAs($owner, 'api')
            ->getJson("/api/industry/job-applications/{$application->id}")
            ->assertOk()
            ->assertJsonPath('data.applicant.username', $applicant->username)
            ->assertJsonPath('data.applicant.has_verified_badge', $applicant->hasVerifiedBadge());
    }

    public function test_custom_apply_saves_manual_input_data(): void
    {
        $applicant = $this->createPremiumApplicant();
        $jobPost = $this->createJobPost();

        $pdfResume = UploadedFile::fake()->create('custom_resume.pdf', 200, 'application/pdf');

        $response = $this->actingAs($applicant, 'api')->postJson("/api/industry/job-post/{$jobPost->id}/apply", [
            'application_type' => 'custom',
            'full_name' => 'Custom Name',
            'email' => 'custom@example.com',
            'phone_number' => '+123456789',
            'experiences' => '3 years in design',
            'current_position' => 'Senior Designer',
            'expected_salary' => 85000,
            'location' => 'New York, USA',
            'linkedin_url' => 'https://linkedin.com/in/custom',
            'portfolio_url' => 'https://customportfolio.com',
            'cover_letter' => 'My custom cover letter.',
            'about_yourself' => 'About custom applicant.',
            'skills' => 'Figma, Adobe XD, Sketch',
            'resume' => $pdfResume,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.application_type', 'custom');

        $this->assertDatabaseHas('industry_job_applications', [
            'job_id' => $jobPost->id,
            'applicant_id' => $applicant->id,
            'application_type' => 'custom',
            'full_name' => 'Custom Name',
            'email' => 'custom@example.com',
            'experiences' => '3 years in design',
            'current_position' => 'Senior Designer',
            'location' => 'New York, USA',
            'about_yourself' => 'About custom applicant.',
        ]);

        $application = IndustryJobApplication::where('applicant_id', $applicant->id)->first();
        $this->assertSame(['Figma', 'Adobe XD', 'Sketch'], $application->skills);
    }

    public function test_quick_apply_auto_populates_name_about_skills_and_meta_from_user_profile(): void
    {
        $applicant = $this->createPremiumApplicant();
        $jobPost = $this->createJobPost();

        $skill1 = Skill::create(['name' => 'Figma']);
        $skill2 = Skill::create(['name' => 'UI/UX Design']);
        $skill3 = Skill::create(['name' => 'Prototyping']);

        $state = State::create([
            'name' => 'Dhaka',
            'code' => 'DHA',
            'slug' => 'dhaka',
        ]);

        $applicant->profile->update([
            'country' => 'Bangladesh',
            'state_id' => $state->id,
            'about' => 'Passionate designer turning complex needs into accessible experiences.',
            'skills_id' => [$skill1->id, $skill2->id, $skill3->id],
        ]);

        $pdfResume = UploadedFile::fake()->create('quick_resume.pdf', 300, 'application/pdf');

        // In Quick apply mode, user doesn't submit full_name, about_yourself, skills, location, or current_position
        $response = $this->actingAs($applicant, 'api')->postJson("/api/industry/job-post/{$jobPost->id}/apply", [
            'application_type' => 'quick',
            'email' => 'ashik@example.com',
            'phone_number' => '+8801234567890',
            'expected_salary' => 95000,
            'resume' => $pdfResume,
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.application_type', 'quick');

        $this->assertDatabaseHas('industry_job_applications', [
            'job_id' => $jobPost->id,
            'applicant_id' => $applicant->id,
            'application_type' => 'quick',
            'full_name' => 'Sheikh Muhammad Ashik', // Populated from user's first_name + last_name
            'email' => 'ashik@example.com',
            'phone_number' => '+8801234567890',
            'current_position' => 'UI/UX Designer', // Fallback from user's title
            'location' => 'Dhaka, Bangladesh', // Fallback from state name and country
            'about_yourself' => 'Passionate designer turning complex needs into accessible experiences.', // From profile->about
        ]);

        $application = IndustryJobApplication::where('applicant_id', $applicant->id)->first();

        // Verify skills are saved as string names (not IDs)
        $this->assertEqualsCanonicalizing(['Figma', 'UI/UX Design', 'Prototyping'], $application->skills);

        // Verify application_id format
        $this->assertNotNull($application->application_id);
        $this->assertEquals(6, strlen($application->application_id));
        $this->assertStringStartsWith((string) $jobPost->id, $application->application_id);
    }

    public function test_generate_unique_application_id_format_and_lengths(): void
    {
        // 1-digit job ID: 1 + 5 = 6 characters
        $id1 = IndustryJobApplication::generateUniqueApplicationId(3);
        $this->assertEquals(6, strlen($id1));
        $this->assertStringStartsWith('3', $id1);
        $this->assertMatchesRegularExpression('/^3[23456789ABCDEFGHJKLMNPQRSTUVWXYZ]{5}$/', $id1);

        // 2-digit job ID: 2 + 4 = 6 characters
        $id2 = IndustryJobApplication::generateUniqueApplicationId(42);
        $this->assertEquals(6, strlen($id2));
        $this->assertStringStartsWith('42', $id2);
        $this->assertMatchesRegularExpression('/^42[23456789ABCDEFGHJKLMNPQRSTUVWXYZ]{4}$/', $id2);

        // 3-digit job ID: 3 + 3 = 6 characters
        $id3 = IndustryJobApplication::generateUniqueApplicationId(250);
        $this->assertEquals(6, strlen($id3));
        $this->assertStringStartsWith('250', $id3);
        $this->assertMatchesRegularExpression('/^250[23456789ABCDEFGHJKLMNPQRSTUVWXYZ]{3}$/', $id3);

        // 4-digit job ID: 4 + 3 = 7 characters
        $id4 = IndustryJobApplication::generateUniqueApplicationId(1024);
        $this->assertEquals(7, strlen($id4));
        $this->assertStringStartsWith('1024', $id4);
        $this->assertMatchesRegularExpression('/^1024[23456789ABCDEFGHJKLMNPQRSTUVWXYZ]{3}$/', $id4);
    }

    public function test_model_boot_creates_application_id_automatically_when_omitted(): void
    {
        $applicant = $this->createPremiumApplicant();
        $jobPost = $this->createJobPost();

        $app = IndustryJobApplication::create([
            'job_id' => $jobPost->id,
            'applicant_id' => $applicant->id,
            'full_name' => 'Auto ID Applicant',
            'email' => 'auto@example.com',
            'resume_path' => 'resumes/auto.pdf',
            'status' => 'pending',
        ]);

        $this->assertNotNull($app->application_id);
        $this->assertEquals(6, strlen($app->application_id));
        $this->assertStringStartsWith((string) $jobPost->id, $app->application_id);
    }

    public function test_a_cv_is_kept_private_and_opens_only_through_a_short_lived_signed_link(): void
    {
        Notification::fake();
        $applicant = $this->createPremiumApplicant();
        $jobPost = $this->createJobPost();

        $this->actingAs($applicant, 'api')
            ->postJson("/api/industry/job-post/{$jobPost->id}/apply", $this->applyPayload())
            ->assertCreated();
        $application = IndustryJobApplication::where('applicant_id', $applicant->id)->firstOrFail();

        // Stored on the private disk, nothing on the public one.
        Storage::disk('local')->assertExists($application->resume_path);
        Storage::disk('public')->assertMissing($application->resume_path);
        $this->assertStringStartsWith('resumes/industry_jobs/', $application->resume_path);

        $owner = $jobPost->industry->creator;
        $owner->assignRole(Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']));
        UserProfile::create(['user_id' => $owner->id, 'country' => 'United States']);

        $url = $this->actingAs($owner, 'api')
            ->getJson("/api/industry/job-applications/{$application->id}")
            ->assertOk()
            ->json('data.resume_url');

        $this->assertStringContainsString("/api/job-applications/{$application->id}/resume", $url);
        $this->assertStringContainsString('signature=', $url);
        $this->assertStringNotContainsString('/storage/', $url);

        // The link opens the file without a login (a new browser tab has no token)...
        $response = $this->get($url);
        $response->assertOk();
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('CV - Industry Applicant.pdf', (string) $response->headers->get('Content-Disposition'));

        // ...but not with a changed signature, without one, or once it has expired.
        $this->get(preg_replace('/signature=[^&]+/', 'signature=forged', $url))->assertForbidden();
        $this->get("/api/job-applications/{$application->id}/resume")->assertForbidden();
        $this->travel(61)->minutes();
        $this->get($url)->assertForbidden();
    }

    public function test_an_applicant_can_send_several_files_and_each_opens_through_its_own_signed_link(): void
    {
        Notification::fake();
        $applicant = $this->createPremiumApplicant();
        $jobPost = $this->createJobPost();

        $payload = $this->applyPayload();
        unset($payload['resume']);
        $payload['resumes'] = [
            UploadedFile::fake()->create('Jane Resume.pdf', 120, 'application/pdf'),
            UploadedFile::fake()->create('Jane CV (2026).docx', 80, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
            UploadedFile::fake()->image('Licence.png'),
        ];

        $files = $this->actingAs($applicant, 'api')
            ->postJson("/api/industry/job-post/{$jobPost->id}/apply", $payload)
            ->assertCreated()
            ->json('data.attachments');

        $application = IndustryJobApplication::where('applicant_id', $applicant->id)->firstOrFail();

        // Kept in the order given; the first is also the CV older clients read.
        $this->assertSame(['Jane Resume.pdf', 'Jane CV (2026).docx', 'Licence.png'], array_column($files, 'name'));
        $this->assertSame($application->attachments()->first()->path, $application->resume_path);
        foreach ($application->attachments as $attachment) {
            Storage::disk('local')->assertExists($attachment->path);
        }

        // The company sees every file; each link opens that file under the name it was sent with.
        $owner = $jobPost->industry->creator;
        $owner->assignRole(Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']));
        UserProfile::create(['user_id' => $owner->id, 'country' => 'United States']);
        $shown = $this->actingAs($owner, 'api')
            ->getJson("/api/industry/job-applications/{$application->id}")
            ->assertOk()
            ->json('data.attachments');
        $this->assertCount(3, $shown);

        $response = $this->get($shown[1]['url']);
        $response->assertOk();
        $this->assertStringContainsString('Jane CV 2026.docx', (string) $response->headers->get('Content-Disposition'));

        // A link only works signed, and only for a file of that application.
        $this->get(preg_replace('/signature=[^&]+/', 'signature=forged', $shown[0]['url']))->assertForbidden();
        $other = IndustryJobApplication::create([
            'job_id' => $jobPost->id, 'applicant_id' => $owner->id, 'full_name' => 'Other', 'email' => 'o@example.com',
            'resume_path' => 'resumes/industry_jobs/other.pdf', 'status' => 'pending',
        ]);
        $foreign = url(\Illuminate\Support\Facades\URL::temporarySignedRoute('job-applications.attachment', now()->addMinutes(5), [
            'application' => $other->id, 'attachment' => $shown[0]['id'],
        ], absolute: false));
        $this->get($foreign)->assertNotFound();

        // The applicant sees them in My Applications too.
        $this->assertCount(3, $this->actingAs($applicant, 'api')->getJson('/api/industry/my-job-applications')->json('data.0.attachments'));
    }

    public function test_one_file_as_before_still_works_and_too_many_files_are_refused(): void
    {
        Notification::fake();
        $applicant = $this->createPremiumApplicant();
        $jobPost = $this->createJobPost();

        // No file at all.
        $payload = $this->applyPayload();
        unset($payload['resume']);
        $this->actingAs($applicant, 'api')
            ->postJson("/api/industry/job-post/{$jobPost->id}/apply", $payload)
            ->assertUnprocessable();

        // More than the limit.
        $payload['resumes'] = array_map(fn (int $i) => UploadedFile::fake()->create("file{$i}.pdf", 10, 'application/pdf'), range(1, 11));
        $this->actingAs($applicant, 'api')
            ->postJson("/api/industry/job-post/{$jobPost->id}/apply", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('resumes');
        $this->assertSame(0, IndustryJobApplication::count());

        // The single `resume` older apps send.
        $files = $this->actingAs($applicant, 'api')
            ->postJson("/api/industry/job-post/{$jobPost->id}/apply", $this->applyPayload())
            ->assertCreated()
            ->json('data.attachments');
        $this->assertSame(['resume.pdf'], array_column($files, 'name'));
    }

    public function test_an_application_from_before_attachments_lists_its_cv_as_the_one_file(): void
    {
        $applicant = $this->createPremiumApplicant();
        $jobPost = $this->createJobPost();
        Storage::disk('local')->put('resumes/industry_jobs/legacy.pdf', 'cv');
        $application = IndustryJobApplication::create([
            'job_id' => $jobPost->id, 'applicant_id' => $applicant->id, 'full_name' => 'Legacy Person', 'email' => 'l@example.com',
            'resume_path' => 'resumes/industry_jobs/legacy.pdf', 'status' => 'pending',
        ]);

        $files = $application->attachmentList();

        $this->assertCount(1, $files);
        $this->assertNull($files[0]['id']);
        $this->assertSame('CV - Legacy Person.pdf', $files[0]['name']);
        $this->get($files[0]['url'])->assertOk();
    }

    public function test_a_cv_uploaded_while_cvs_were_public_still_opens_and_the_command_moves_it_to_the_private_disk(): void
    {
        $applicant = $this->createPremiumApplicant();
        $jobPost = $this->createJobPost();
        Storage::disk('public')->put('resumes/industry_jobs/old-cv.pdf', 'old cv bytes');
        $application = IndustryJobApplication::create([
            'job_id' => $jobPost->id,
            'applicant_id' => $applicant->id,
            'full_name' => 'Old Applicant',
            'email' => 'old@example.com',
            'resume_path' => 'resumes/industry_jobs/old-cv.pdf',
            'status' => 'pending',
        ]);

        $this->get($application->resume_url)->assertOk();

        // A dry run changes nothing.
        $this->artisan('resumes:make-private', ['--dry-run' => true])->assertSuccessful();
        Storage::disk('public')->assertExists('resumes/industry_jobs/old-cv.pdf');
        Storage::disk('local')->assertMissing('resumes/industry_jobs/old-cv.pdf');

        $this->artisan('resumes:make-private')
            ->expectsOutputToContain('1 moved, 0 already private, 0 failed')
            ->assertSuccessful();
        Storage::disk('public')->assertMissing('resumes/industry_jobs/old-cv.pdf');
        $this->assertSame('old cv bytes', Storage::disk('local')->get('resumes/industry_jobs/old-cv.pdf'));

        // Same path, so the database is untouched and the link still works.
        $this->get($application->fresh()->resume_url)->assertOk();

        // Running it again is harmless.
        $this->artisan('resumes:make-private')->expectsOutputToContain('0 moved')->assertSuccessful();
    }

    public function test_deleting_a_members_files_also_removes_their_private_cv(): void
    {
        Storage::disk('local')->put('resumes/industry_jobs/gone.pdf', 'cv');
        Storage::disk('public')->put('posts/photo.webp', 'img');

        (new CleanupUserFiles(['resumes/industry_jobs/gone.pdf', 'posts/photo.webp']))->handle();

        Storage::disk('local')->assertMissing('resumes/industry_jobs/gone.pdf');
        Storage::disk('public')->assertMissing('posts/photo.webp');
    }
}
