<?php

namespace Tests\Feature;

use App\Enums\IndustryJobPostStatus;
use App\Jobs\SendOfferAnnouncement;
use App\Models\AcademiaMedicalResidency;
use App\Models\Industry;
use App\Models\IndustryJobPost;
use App\Models\MemberEmail;
use App\Models\Publication;
use App\Models\State;
use App\Models\User;
use App\Models\UserProfile;
use App\Notifications\OfferAnnouncementNotification;
use App\Notifications\WeeklyDigestNotification;
use App\Services\Notifications\BulkEmailBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class MemberAlertEmailsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $profile
     */
    private function member(array $profile = [], string $role = 'user'): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create(['is_verified' => true]);
        $user->assignRole(Role::firstOrCreate(['name' => $role, 'guard_name' => 'api']));
        UserProfile::create(['user_id' => $user->id] + $profile + [
            'notify_jobs' => true,
            'notify_publications' => true,
            'notify_residency' => true,
            'notify_offers' => true,
        ]);

        return $user;
    }

    private function publishedJob(string $title, string $network): IndustryJobPost
    {
        $owner = User::factory()->create(['is_verified' => true]);
        $industry = Industry::create([
            'created_by' => $owner->id,
            'name' => 'Brain Labs',
            'slug' => 'brain-labs-'.uniqid(),
            'status' => 'approved',
        ]);

        return IndustryJobPost::create([
            'industry_id' => $industry->id,
            'created_by' => $owner->id,
            'job_title' => $title,
            'slug' => 'job-'.uniqid(),
            'job_description' => 'Great role.',
            'network_type' => $network,
            'work_mode' => 'remote',
            'email' => 'jobs@example.com',
            'status' => IndustryJobPostStatus::PUBLISHED->value,
            'reviewed_at' => now()->subDay(),
        ]);
    }

    public function test_the_profile_alert_switches_are_the_notification_settings(): void
    {
        $member = $this->member(['notify_jobs' => false]);

        $categories = collect($this->actingAs($member, 'api')
            ->getJson('/api/user/notification-preferences')
            ->assertOk()
            ->json('data.categories'))->keyBy('key');

        $this->assertFalse($categories['job_alerts']['channels']['email']);
        $this->assertTrue($categories['offers']['channels']['email']);

        $this->actingAs($member, 'api')
            ->putJson('/api/user/notification-preferences', [
                'preferences' => [
                    ['category' => 'job_alerts', 'channel' => 'email', 'enabled' => true],
                    ['category' => 'offers', 'channel' => 'email', 'enabled' => false],
                ],
            ])
            ->assertOk();

        $this->assertTrue($member->profile->fresh()->notify_jobs);
        $this->assertFalse($member->profile->fresh()->notify_offers);
        $this->assertDatabaseCount('user_notification_preferences', 0);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(now()->startOfWeek()->setTime(10, 0));
    }

    /**
     * @return list<string>
     */
    private function sectionsSentTo(User $member): array
    {
        $sections = [];
        Notification::assertSentTo($member, WeeklyDigestNotification::class, function (WeeklyDigestNotification $n) use (&$sections): bool {
            $sections = array_column($n->sections, 'category');

            return true;
        });

        return $sections;
    }

    public function test_members_get_one_monday_email_with_a_section_for_each_switch_that_is_on(): void
    {
        Notification::fake();

        $missouri = State::create(['name' => 'Missouri', 'code' => 'MO', 'slug' => 'missouri']);
        $everything = $this->member(['field_study' => 'Counseling Psychology', 'state_id' => $missouri->id]);
        $noJobs = $this->member(['field_study' => 'Counseling Psychology', 'state_id' => $missouri->id, 'notify_jobs' => false]);
        $allOff = $this->member(['field_study' => 'Counseling Psychology', 'notify_jobs' => false, 'notify_publications' => false, 'notify_residency' => false]);

        $this->publishedJob('Clinical Psychologist', 'psychology');
        Publication::factory()->create(['network_type' => 'psychology', 'status' => 'active', 'title' => 'Therapy outcomes']);
        AcademiaMedicalResidency::create(['state_id' => $missouri->id, 'program_name' => 'Psychiatry Residency', 'location' => 'St. Louis']);

        $this->artisan('member-alerts:send-weekly')->assertSuccessful();
        $this->artisan('member-alerts:send-weekly')->assertSuccessful();

        Notification::assertSentToTimes($everything, WeeklyDigestNotification::class, 1);
        $this->assertSame(['job_alerts', 'publication_alerts', 'program_updates'], $this->sectionsSentTo($everything));
        $this->assertSame(['publication_alerts', 'program_updates'], $this->sectionsSentTo($noJobs));
        Notification::assertNotSentTo($allOff, WeeklyDigestNotification::class);
    }

    public function test_the_jobs_section_holds_only_new_jobs_of_the_members_field(): void
    {
        Notification::fake();

        $psychologist = $this->member(['field_study' => 'Counseling Psychology', 'notify_publications' => false]);
        $neuroscientist = $this->member(['field_study' => 'Cognitive Neuroscience', 'notify_publications' => false]);

        $this->publishedJob('Clinical Psychologist', 'psychology');
        $oldJob = $this->publishedJob('Old Psychology Role', 'psychology');
        $oldJob->forceFill(['reviewed_at' => now()->subDays(20)])->save();

        $this->artisan('member-alerts:send-weekly')->assertSuccessful();

        Notification::assertSentTo($psychologist, WeeklyDigestNotification::class,
            fn (WeeklyDigestNotification $n): bool => $n->sections[0]['total'] === 1
                && $n->sections[0]['items'][0]['title'] === 'Clinical Psychologist');
        Notification::assertNotSentTo($neuroscientist, WeeklyDigestNotification::class);
    }

    public function test_the_programs_section_links_to_the_members_state(): void
    {
        Notification::fake();

        $missouri = State::create(['name' => 'Missouri', 'code' => 'MO', 'slug' => 'missouri']);
        $texas = State::create(['name' => 'Texas', 'code' => 'TX', 'slug' => 'texas']);
        $inMissouri = $this->member(['state_id' => $missouri->id]);
        $inTexas = $this->member(['state_id' => $texas->id]);

        AcademiaMedicalResidency::create(['state_id' => $missouri->id, 'program_name' => 'Psychiatry Residency', 'location' => 'St. Louis']);

        $this->artisan('member-alerts:send-weekly')->assertSuccessful();

        Notification::assertSentTo($inMissouri, WeeklyDigestNotification::class,
            fn (WeeklyDigestNotification $n): bool => $n->sections[0]['title'] === 'New programs in Missouri'
                && str_ends_with($n->sections[0]['items'][0]['url'], '/mu/academia/mo/medical-residencies'));
        Notification::assertNotSentTo($inTexas, WeeklyDigestNotification::class);
    }

    public function test_nothing_is_sent_on_other_days(): void
    {
        Notification::fake();

        $member = $this->member(['field_study' => 'Psychology']);
        $this->publishedJob('Clinical Psychologist', 'psychology');
        $this->travelTo(now()->addDays(2));

        $this->artisan('member-alerts:send-weekly')->assertSuccessful();

        Notification::assertNotSentTo($member, WeeklyDigestNotification::class);
    }

    public function test_the_daily_limit_holds_the_rest_of_the_week_for_the_next_day(): void
    {
        Notification::fake();
        config(['notifications.bulk_daily_limit' => 2]);

        $members = collect(range(1, 3))->map(fn () => $this->member(['field_study' => 'Psychology']));
        $this->publishedJob('Clinical Psychologist', 'psychology');

        $this->artisan('member-alerts:send-weekly')->assertSuccessful();
        Notification::assertCount(2);

        $this->artisan('member-alerts:send-weekly')->assertSuccessful();
        Notification::assertCount(2);

        $this->travelTo(now()->addDay());
        $this->artisan('member-alerts:send-weekly')->assertSuccessful();

        Notification::assertCount(3);
        $members->each(fn (User $member) => Notification::assertSentToTimes($member, WeeklyDigestNotification::class, 1));

        $this->travelTo(now()->addDay());
        $this->artisan('member-alerts:send-weekly')->assertSuccessful();
        Notification::assertCount(3);
    }

    public function test_the_email_has_an_unsubscribe_link_per_section_and_for_the_whole_email(): void
    {
        $member = $this->member();

        $html = (string) (new WeeklyDigestNotification([[
            'category' => 'job_alerts',
            'noun' => 'job',
            'title' => 'New jobs in your field',
            'items' => [['title' => 'Lab Manager', 'meta' => null, 'url' => 'https://example.com/job']],
            'total' => 1,
            'linkLabel' => 'See all jobs',
            'linkUrl' => 'https://example.com/jobs',
        ]]))->toMail($member)->render();

        $this->assertStringContainsString('Lab Manager', $html);
        $this->assertStringContainsString('/api/notifications/unsubscribe/'.$member->id.'/job_alerts', $html);
        $this->assertStringContainsString('/api/notifications/unsubscribe/'.$member->id.'/weekly_digest', $html);
    }

    public function test_the_unsubscribe_link_turns_the_email_off_without_signing_in(): void
    {
        $member = $this->member();
        $url = URL::signedRoute('notifications.unsubscribe', ['user' => $member->id, 'category' => 'job_alerts'], absolute: false);

        $this->get($url)->assertRedirectContains('/unsubscribed?topic=');
        $this->assertFalse($member->profile->fresh()->notify_jobs);
        $this->assertTrue($member->profile->fresh()->notify_publications);

        $offers = URL::signedRoute('notifications.unsubscribe', ['user' => $member->id, 'category' => 'offers'], absolute: false);
        $this->post($offers)->assertOk();
        $this->assertFalse($member->profile->fresh()->notify_offers);
    }

    public function test_unsubscribing_from_the_monday_email_turns_off_all_its_sections(): void
    {
        $member = $this->member();
        $url = URL::signedRoute('notifications.unsubscribe', ['user' => $member->id, 'category' => 'weekly_digest'], absolute: false);

        $this->post($url)->assertOk();

        $profile = $member->profile->fresh();
        $this->assertFalse($profile->notify_jobs);
        $this->assertFalse($profile->notify_publications);
        $this->assertFalse($profile->notify_residency);
        $this->assertTrue($profile->notify_offers);
    }

    public function test_an_unsigned_or_locked_unsubscribe_link_changes_nothing(): void
    {
        $member = $this->member();

        $this->get('/api/notifications/unsubscribe/'.$member->id.'/job_alerts')->assertForbidden();

        $locked = URL::signedRoute('notifications.unsubscribe', ['user' => $member->id, 'category' => 'account_security'], absolute: false);
        $this->get($locked)->assertRedirect();

        $this->assertTrue($member->profile->fresh()->notify_jobs);
        $this->assertDatabaseCount('user_notification_preferences', 0);
    }

    public function test_an_admin_emails_an_offer_only_to_members_who_agreed(): void
    {
        Notification::fake();

        $admin = $this->member([], 'admin');
        $agreed = $this->member();
        $declined = $this->member(['notify_offers' => false]);

        $this->actingAs($admin, 'api')
            ->getJson('/api/admin/member-emails/offer/audience')
            ->assertOk()
            ->assertJsonPath('data.recipients', 1);

        $this->actingAs($admin, 'api')
            ->postJson('/api/admin/member-emails/offer', [
                'subject' => '20% off Premium',
                'heading' => 'Premium is 20% off this week',
                'message' => 'Upgrade before Sunday.',
                'button_label' => 'See plans',
                'button_url' => 'https://mindunite.com/mu/subscription',
            ])
            ->assertOk()
            ->assertJsonPath('data.recipients', 1);

        Notification::assertSentTo($agreed, OfferAnnouncementNotification::class);
        Notification::assertNotSentTo($declined, OfferAnnouncementNotification::class);
        Notification::assertNotSentTo($admin, OfferAnnouncementNotification::class);
    }

    public function test_offer_emails_keep_to_the_daily_limit_and_finish_the_next_day(): void
    {
        Notification::fake();
        Bus::fake([SendOfferAnnouncement::class]);
        config(['notifications.bulk_daily_limit' => 2]);

        $members = collect(range(1, 3))->map(fn () => $this->member());
        $email = MemberEmail::factory()->create(['recipient_count' => 3]);

        (new SendOfferAnnouncement($email))->handle(app(BulkEmailBudget::class));

        Notification::assertCount(2);
        Notification::assertNotSentTo($members[2], OfferAnnouncementNotification::class);
        Bus::assertDispatched(SendOfferAnnouncement::class, fn (SendOfferAnnouncement $job): bool => $job->memberEmail->is($email));
        $email->refresh();
        $this->assertSame(MemberEmail::STATUS_SENDING, $email->status);
        $this->assertSame(2, $email->sent_count);
        $this->assertSame(3, $email->recipient_count);
        $this->assertNotNull($email->next_batch_at);

        $this->travelTo(now()->addDay());
        (new SendOfferAnnouncement($email))->handle(app(BulkEmailBudget::class));

        Notification::assertCount(3);
        $members->each(fn (User $member) => Notification::assertSentToTimes($member, OfferAnnouncementNotification::class, 1));
        $email->refresh();
        $this->assertSame(MemberEmail::STATUS_SENT, $email->status);
        $this->assertSame(3, $email->sent_count);
        $this->assertNull($email->next_batch_at);
        $this->assertNotNull($email->finished_at);
        $this->assertSame(3, $email->recipients()->count());
    }

    public function test_sent_offer_emails_are_kept_for_admins_to_look_back_on(): void
    {
        Notification::fake();

        $admin = $this->member([], 'admin');
        $admin->update(['first_name' => 'Ada', 'last_name' => 'Admin']);
        $agreed = $this->member();
        $agreed->update(['first_name' => 'Maya', 'last_name' => 'Rahman']);
        $this->member(['notify_offers' => false]);

        $id = $this->actingAs($admin, 'api')
            ->postJson('/api/admin/member-emails/offer', [
                'subject' => '20% off Premium',
                'heading' => 'Premium is 20% off',
                'message' => 'Upgrade before Sunday.',
            ])
            ->assertOk()
            ->json('data.id');

        $this->actingAs($admin, 'api')->postJson('/api/admin/member-emails/offer', [
            'subject' => 'Only a test', 'heading' => 'Test', 'message' => 'Test', 'test' => true,
        ])->assertOk();

        $this->actingAs($admin, 'api')
            ->getJson('/api/admin/member-emails')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.subject', '20% off Premium')
            ->assertJsonPath('data.0.status', 'sent')
            ->assertJsonPath('data.0.sent_count', 1)
            ->assertJsonPath('data.0.recipient_count', 1)
            ->assertJsonPath('data.0.sent_by', 'Ada Admin');

        $this->assertStringContainsString('Upgrade before Sunday.', $this->actingAs($admin, 'api')
            ->getJson("/api/admin/member-emails/{$id}")
            ->assertOk()
            ->assertJsonPath('data.message', 'Upgrade before Sunday.')
            ->json('data.html'));

        $this->actingAs($admin, 'api')
            ->getJson("/api/admin/member-emails/{$id}/recipients?search=maya")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user_id', $agreed->id)
            ->assertJsonPath('data.0.name', 'Maya Rahman');

        $this->actingAs($admin, 'api')
            ->getJson("/api/admin/member-emails/{$id}/recipients?search=nobody")
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->actingAs($agreed, 'api')->getJson('/api/admin/member-emails')->assertForbidden();
    }

    public function test_an_admin_previews_the_offer_email_while_writing_it_without_sending_it(): void
    {
        Notification::fake();

        $admin = $this->member([], 'admin');
        $this->member();

        $response = $this->actingAs($admin, 'api')
            ->postJson('/api/admin/member-emails/offer/preview', [
                'subject' => '20% off Premium',
                'heading' => 'Premium is <b>20% off</b>',
                'message' => "Upgrade before Sunday.\nSee you there.",
                'button_label' => 'See plans',
                'button_url' => 'http://not-secure.example.com',
            ])
            ->assertOk()
            ->assertJsonPath('data.subject', '20% off Premium')
            ->assertJsonPath('data.button_url_invalid', true);

        $html = $response->json('data.html');
        $this->assertStringContainsString('Premium is &lt;b&gt;20% off&lt;/b&gt;', $html);
        $this->assertStringContainsString('Upgrade before Sunday.<br />', $html);
        $this->assertStringNotContainsString('See plans', $html);
        $this->assertStringNotContainsString('/api/notifications/unsubscribe/', $html);

        $this->actingAs($admin, 'api')->postJson('/api/admin/member-emails/offer/preview', [])->assertOk();
        Notification::assertNothingSent();
    }

    public function test_members_cannot_use_the_offer_preview(): void
    {
        $this->actingAs($this->member(), 'api')
            ->postJson('/api/admin/member-emails/offer/preview', ['subject' => 'x'])
            ->assertForbidden();
    }

    public function test_an_admin_can_send_a_test_offer_to_themself(): void
    {
        Notification::fake();

        $admin = $this->member([], 'admin');

        $this->actingAs($admin, 'api')
            ->postJson('/api/admin/member-emails/offer', [
                'subject' => 'Test',
                'heading' => 'Test',
                'message' => 'Test',
                'test' => true,
            ])
            ->assertOk();

        Notification::assertSentTo(new AnonymousNotifiable, OfferAnnouncementNotification::class,
            fn ($notification, array $channels, AnonymousNotifiable $notifiable): bool => $notifiable->routes['mail'] === $admin->email);
    }
}
