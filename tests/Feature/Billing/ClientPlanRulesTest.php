<?php

namespace Tests\Feature\Billing;

use App\Enums\IndustryJobPostStatus;
use App\Enums\PlanType;
use App\Models\Connection;
use App\Models\Conversation;
use App\Models\Education;
use App\Models\Industry;
use App\Models\IndustryJobPost;
use App\Models\Institution;
use App\Models\Plan;
use App\Models\Publication;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserProfile;
use App\Notifications\SubscriptionUpdateNotification;
use App\Services\Billing\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Mockery\MockInterface;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Stripe\Event;
use Tests\TestCase;

/**
 * The plan rules the client confirmed before launch (Dec 2026): Basic members message their
 * connections only (direct messaging is paid), applying to jobs is Premium only, a 3-day grace period after a failed renewal, a plan
 * switched off for new buyers keeps its members, read-only publications after a plan ends,
 * and complimentary plans given by an admin.
 */
class ClientPlanRulesTest extends TestCase
{
    use RefreshDatabase;

    private Plan $premium;

    private Plan $industryPlan;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Notification::fake();

        $this->premium = Plan::create([
            'name' => 'Premium Monthly', 'plan_type' => 'premium', 'billing_rate' => 4.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['job_applications', 'direct_messaging'],
            'stripe_product_id' => 'prod_p', 'stripe_price_id' => 'price_p',
        ]);
        $this->industryPlan = Plan::create([
            'name' => 'Industry Pro Monthly', 'plan_type' => 'industry', 'billing_rate' => 19.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'features' => ['company_profile', 'job_applications', 'job_applications_received'],
            'stripe_product_id' => 'prod_i', 'stripe_price_id' => 'price_i',
        ]);

        $this->admin = User::factory()->create(['first_name' => 'Ada', 'last_name' => 'Admin']);
        $this->admin->assignRole(Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']));
    }

    private function member(): User
    {
        $user = User::factory()->create(['is_verified' => true, 'profile_image' => 'profile_photos/test.jpg', 'title' => 'Researcher']);
        $user->assignRole(Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']));
        UserProfile::create([
            'user_id' => $user->id, 'interests' => ['Neuroscience'], 'about' => 'Bio',
            'setup_education_completed' => true, 'setup_alerts_completed' => true,
        ]);
        $institution = Institution::firstOrCreate(['name' => 'Test University'], ['type' => 'University', 'country' => 'USA', 'is_verified' => true]);
        Education::create([
            'user_id' => $user->id, 'institution_id' => $institution->id, 'degree' => "Bachelor's Degree",
            'field_study' => 'Neuroscience', 'start_month' => 'January', 'start_year' => '2020', 'is_current' => true,
        ]);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function subscribe(User $user, Plan $plan, array $attributes = []): Subscription
    {
        return Subscription::create(array_merge([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'platform' => 'stripe',
            'provider_subscription_id' => 'sub_'.$user->id, 'status' => 'active',
            'current_period_start' => now()->subDay(), 'current_period_end' => now()->addDays(29),
        ], $attributes));
    }

    private function job(?Industry $industry = null): IndustryJobPost
    {
        if (! $industry) {
            $owner = User::factory()->create(['is_verified' => true]);
            $industry = Industry::create(['created_by' => $owner->id, 'name' => 'Acme Labs', 'slug' => 'acme-'.uniqid(), 'status' => 'approved']);
        }

        return IndustryJobPost::create([
            'job_id' => 'JOB-'.uniqid(), 'industry_id' => $industry->id, 'created_by' => $industry->created_by,
            'job_title' => 'Research Assistant', 'slug' => 'ra-'.uniqid(), 'job_description' => 'Help with studies.',
            'work_mode' => 'remote', 'employment_type' => 'full-time', 'email' => 'jobs@acme.test',
            'status' => IndustryJobPostStatus::PUBLISHED->value,
        ]);
    }

    // ---------------------------------------------------------------- messaging

    private function connect(User $a, User $b): void
    {
        Connection::create(['sender_id' => $a->id, 'receiver_id' => $b->id, 'status' => Connection::STATUS_ACCEPTED, 'responded_at' => now()]);
    }

    public function test_a_basic_member_cannot_message_someone_they_are_not_connected_with(): void
    {
        $sender = $this->member();
        $recipient = $this->member();

        $this->actingAs($sender, 'api')
            ->postJson("/api/conversations/with/{$recipient->id}")
            ->assertForbidden()
            ->assertJsonPath('code', 'plan_required');

        $conversation = Conversation::betweenUsers($sender->id, $recipient->id);
        $this->actingAs($sender, 'api')
            ->postJson("/api/conversations/{$conversation->id}/messages", ['type' => 'text', 'message' => 'Hi'])
            ->assertForbidden();
    }

    public function test_a_basic_member_can_message_a_connection(): void
    {
        $sender = $this->member();
        $recipient = $this->member();
        $this->connect($sender, $recipient);

        $conversationId = $this->actingAs($sender, 'api')
            ->postJson("/api/conversations/with/{$recipient->id}")
            ->assertOk()
            ->json('data.id');

        $this->actingAs($sender, 'api')
            ->postJson("/api/conversations/{$conversationId}/messages", ['type' => 'text', 'message' => 'Hello there'])
            ->assertSuccessful();
    }

    public function test_a_premium_member_can_message_anyone_and_a_basic_member_can_reply(): void
    {
        $sender = $this->member();
        $recipient = $this->member();
        $this->subscribe($sender, $this->premium);

        $conversationId = $this->actingAs($sender, 'api')
            ->postJson("/api/conversations/with/{$recipient->id}")
            ->assertOk()
            ->json('data.id');

        $this->actingAs($sender, 'api')
            ->postJson("/api/conversations/{$conversationId}/messages", ['type' => 'text', 'message' => 'Hello'])
            ->assertSuccessful();

        $this->actingAs($recipient, 'api')
            ->getJson("/api/conversations/{$conversationId}/messages")
            ->assertOk()
            ->assertJsonPath('other_user.can_message', true);
        $this->actingAs($recipient, 'api')
            ->postJson("/api/conversations/{$conversationId}/messages", ['type' => 'text', 'message' => 'Thanks'])
            ->assertSuccessful();

        // Opening that conversation from the sender's profile works too; it is not a new one.
        $this->actingAs($recipient, 'api')
            ->postJson("/api/conversations/with/{$sender->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $conversationId);
    }

    // ---------------------------------------------------------------- jobs

    public function test_premium_and_industry_pro_members_can_apply_to_jobs_but_basic_cannot(): void
    {
        $job = $this->job();

        $this->actingAs($this->member(), 'api')
            ->postJson("/api/industry/job-post/{$job->id}/apply", [])
            ->assertForbidden()
            ->assertJsonPath('message', 'You need an active Premium or Industry Pro plan to apply for jobs.');

        // Industry Pro members may apply too (client decision, 2026-12-28).
        $industryUser = $this->member();
        $this->subscribe($industryUser, $this->industryPlan);
        $this->assertNotSame(403, $this->actingAs($industryUser, 'api')->postJson("/api/industry/job-post/{$job->id}/apply", [])->status());

        // Past the plan check: what is left is the application form itself.
        $premiumUser = $this->member();
        $this->subscribe($premiumUser, $this->premium);
        $this->assertNotSame(403, $this->actingAs($premiumUser, 'api')->postJson("/api/industry/job-post/{$job->id}/apply", [])->status());
    }

    // ---------------------------------------------------------------- grace period

    public function test_a_failed_renewal_keeps_access_for_three_days(): void
    {
        $user = $this->member();
        $subscription = $this->subscribe($user, $this->premium);

        $subscription->update(['status' => 'past_due']);
        $this->assertNotNull($subscription->fresh()->payment_failed_at);
        $this->assertTrue($user->hasActiveSubscription());
        $this->assertTrue($user->fresh()->hasVerifiedBadge());

        $this->travel(2)->days();
        $this->assertTrue($user->hasActiveSubscription());

        $this->travel(2)->days();
        $this->assertFalse($user->hasActiveSubscription());
        $this->assertFalse($subscription->fresh()->grantsAccess());

        // The card goes through on a later retry: access is back and the clock resets.
        $subscription->update(['status' => 'active', 'current_period_end' => now()->addMonth()]);
        $this->assertNull($subscription->fresh()->payment_failed_at);
        $this->assertTrue($user->hasActiveSubscription());
    }

    public function test_the_failed_payment_email_names_the_last_day_of_access(): void
    {
        $user = $this->member();
        $subscription = $this->subscribe($user, $this->premium, ['provider_subscription_id' => 'sub_x']);
        $subscription->update(['status' => 'past_due']);

        $event = Event::constructFrom(['id' => 'evt_f', 'type' => 'invoice.payment_failed', 'data' => ['object' => [
            'id' => 'in_f', 'subscription' => 'sub_x', 'billing_reason' => 'subscription_cycle', 'amount_due' => 499, 'currency' => 'usd',
        ]]]);
        $this->mock(StripeService::class, function (MockInterface $mock) use ($event): void {
            $mock->shouldReceive('constructEvent')->andReturn($event);
            $mock->shouldReceive('periodDatesFromSubscription')->passthru();
            $mock->shouldReceive('paymentIntentIdForInvoice')->andReturnNull();
            $mock->shouldReceive('findPaymentIntentBySession')->andReturnNull();
        });

        // customer.subscription.updated already marked it past_due: the email must still go out.
        $this->postJson('/api/webhooks/stripe', [], ['Stripe-Signature' => 't=1,v1=test'])->assertOk();

        $lastDay = $subscription->fresh()->graceEndsAt()->setTimezone(config('billing.display_timezone'))->format('M j, Y');
        Notification::assertSentTo($user, SubscriptionUpdateNotification::class, fn (SubscriptionUpdateNotification $n): bool => $n->event === SubscriptionUpdateNotification::PAYMENT_FAILED
            && str_contains(implode(' ', $n->content()['paragraphs']), $lastDay));
    }

    public function test_the_profile_says_until_when_access_lasts_after_a_failed_payment(): void
    {
        $user = $this->member();
        $this->subscribe($user, $this->premium)->update(['status' => 'past_due']);

        $this->actingAs($user, 'api')->getJson('/api/subscriptions/status')
            ->assertOk()
            ->assertJsonPath('data.isActive', true)
            ->assertJsonPath('data.status', 'past_due')
            ->assertJsonPath('data.accessUntil', fn ($value) => is_string($value));
    }

    // ---------------------------------------------------------------- plan switched off

    public function test_switching_a_plan_off_keeps_its_current_members(): void
    {
        $user = $this->member();
        $this->subscribe($user, $this->industryPlan);
        $this->industryPlan->update(['status' => 'inactive']);

        $this->assertNotNull($user->fresh()->activeSubscription());
        $this->assertTrue($user->fresh()->canCreateCompanyPage());
    }

    // ---------------------------------------------------------------- publications

    public function test_after_a_plan_ends_publications_can_be_deleted_but_not_edited_or_republished(): void
    {
        $user = $this->member();
        $this->subscribe($user, $this->premium, ['status' => 'canceled', 'ends_at' => now()->subDay(), 'current_period_end' => now()->subDay()]);
        $publication = Publication::create([
            'creator_id' => $user->id, 'network_type' => 'psychology', 'publication_type' => 'freelance',
            'title' => 'Old Study', 'slug' => 'old-study', 'abstract' => 'Abstract.', 'information_confirmed' => true, 'status' => 'inactive',
        ]);

        $this->actingAs($user, 'api')->putJson("/api/publications/{$publication->id}/update", ['abstract' => 'New text'])
            ->assertForbidden()->assertJsonPath('code', 'plan_required');
        $this->actingAs($user, 'api')->postJson("/api/publications/{$publication->id}/status", ['status' => 'published'])
            ->assertForbidden();
        $this->actingAs($user, 'api')->postJson("/api/publications/{$publication->id}/status", ['status' => 'draft'])
            ->assertOk();
        $this->actingAs($user, 'api')->getJson('/api/publications/my-listings')
            ->assertOk()->assertJsonFragment(['id' => $publication->id]);
        $this->actingAs($user, 'api')->deleteJson("/api/publications/{$publication->id}/delete")
            ->assertOk();

        // And no new ones: the API checks the plan, not only the hidden web button.
        $this->actingAs($user, 'api')->postJson('/api/publications/create', [
            'network_type' => 'psychology', 'publication_type' => 'freelance', 'title' => 'New Study',
            'abstract' => 'Abstract.', 'information_confirmed' => true,
        ])->assertUnprocessable()->assertJsonValidationErrors('subscription');
        $this->assertDatabaseMissing('publications', ['title' => 'New Study']);
    }

    // ---------------------------------------------------------------- complimentary plans

    public function test_an_admin_can_give_a_basic_member_a_free_plan_and_take_it_back(): void
    {
        $user = $this->member();

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/users/{$user->id}/complimentary-plan", ['plan_type' => 'premium', 'ends_at' => now()->addMonth()->toDateString(), 'note' => 'Guest professor'])
            ->assertCreated();

        $gift = Subscription::where('user_id', $user->id)->sole();
        $this->assertSame(Subscription::PLATFORM_COMPLIMENTARY, $gift->platform);
        $this->assertSame($this->admin->id, $gift->granted_by);
        $this->assertTrue($user->hasActiveSubscription());
        Notification::assertSentTo($user, SubscriptionUpdateNotification::class, fn (SubscriptionUpdateNotification $n): bool => $n->event === SubscriptionUpdateNotification::COMPLIMENTARY_GRANTED
            && $n->content()['rows']['Price'] === 'Free (complimentary)');

        // Not twice, and the member cannot "cancel" a gift.
        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/users/{$user->id}/complimentary-plan", ['plan_type' => 'industry'])
            ->assertStatus(422);
        $this->actingAs($user, 'api')->postJson("/api/subscriptions/{$gift->id}/cancel")->assertStatus(422);

        // Revenue and subscriber counts leave it out.
        $this->actingAs($this->admin, 'api')->getJson('/api/admin/subscriptions/overview')
            ->assertOk()
            ->assertJsonPath('data.active', 0)
            ->assertJsonPath('data.complimentary', 1)
            ->assertJsonPath('data.mrr', 0);

        $this->actingAs($this->admin, 'api')->postJson("/api/admin/subscriptions/{$gift->id}/cancel")->assertOk();
        $this->assertFalse($user->fresh()->hasActiveSubscription());
        Notification::assertSentTo($user, SubscriptionUpdateNotification::class, fn (SubscriptionUpdateNotification $n): bool => $n->event === SubscriptionUpdateNotification::ENDED);
    }

    public function test_a_paying_member_is_not_given_a_free_plan(): void
    {
        $user = $this->member();
        $this->subscribe($user, $this->premium);

        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/users/{$user->id}/complimentary-plan", ['plan_type' => 'industry'])
            ->assertStatus(422);
    }

    public function test_a_free_plan_ends_on_its_date_and_paying_replaces_it(): void
    {
        $user = $this->member();
        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/users/{$user->id}/complimentary-plan", ['plan_type' => 'industry', 'ends_at' => now()->addDays(2)->toDateString()])
            ->assertCreated();

        $this->assertTrue($user->hasActiveSubscription(PlanType::INDUSTRY));

        // The gift runs to the end of that day in New York, a few hours past midnight UTC.
        $this->travel(4)->days();
        $this->artisan('subscriptions:reconcile')->assertSuccessful();

        $gift = Subscription::where('user_id', $user->id)->sole();
        $this->assertSame('expired', $gift->status);
        Notification::assertSentTo($user, SubscriptionUpdateNotification::class, fn (SubscriptionUpdateNotification $n): bool => $n->event === SubscriptionUpdateNotification::ENDED
            && str_contains($n->content()['subject'], 'complimentary'));

        // A second gift that runs with no end date is replaced once the member starts paying.
        $this->travelBack();
        $this->actingAs($this->admin, 'api')
            ->postJson("/api/admin/users/{$user->id}/complimentary-plan", ['plan_type' => 'premium'])
            ->assertCreated();
        $this->subscribe($user, $this->premium);

        $this->assertSame(0, Subscription::where('user_id', $user->id)->where('platform', Subscription::PLATFORM_COMPLIMENTARY)->grantingAccess()->count());
        $this->assertTrue($user->hasActiveSubscription());
    }
}
