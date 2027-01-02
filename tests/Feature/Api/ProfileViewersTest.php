<?php

namespace Tests\Feature\Api;

use App\Enums\PlanFeature;
use App\Enums\PlanType;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserBlock;
use App\Models\UserProfile;
use App\Models\UserProfileView;
use App\Notifications\ProfileViewedNotification;
use App\Notifications\ProfileViewsDigestNotification;
use App\Services\Social\ProfileViews;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * "Who viewed your profile", like LinkedIn: everyone sees the count, members whose plan
 * includes Profile Views & Insights see who the viewers were, viewers can browse privately,
 * and owners are notified.
 */
class ProfileViewersTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);

        $this->owner = $this->person();
    }

    private function person(string $role = 'user'): User
    {
        $user = User::factory()->create(['is_verified' => true, 'username' => 'member-'.Str::lower(Str::random(10))]);
        $user->assignRole($role);
        UserProfile::create(['user_id' => $user->id]);

        return $user;
    }

    /** @param list<string> $features */
    private function subscribe(User $user, array $features = [PlanFeature::PROFILE_VIEWS_INSIGHTS->value], string $periodEnd = '+1 month'): Subscription
    {
        $plan = Plan::create([
            'name' => 'Premium '.Str::random(4), 'billing_rate' => 9.99, 'billing_cycle' => 'monthly',
            'status' => 'active', 'plan_type' => PlanType::PREMIUM, 'features' => $features,
        ]);

        return Subscription::create([
            'user_id' => $user->id, 'plan_id' => $plan->id, 'status' => 'active', 'platform' => 'stripe',
            'provider_subscription_id' => 'sub_'.Str::random(8), 'cancel_at_period_end' => false,
            'current_period_end' => now()->modify($periodEnd),
        ]);
    }

    private function browseAs(User $viewer, string $mode): void
    {
        $viewer->profile()->update(['profile_viewing_mode' => $mode]);
        $viewer->refresh();
    }

    private function visit(User $viewer, ?User $profile = null): void
    {
        $profile ??= $this->owner;

        $this->actingAs($viewer, 'api')->getJson("/api/profile/{$profile->username}")->assertOk();
        $this->actingAs($viewer, 'api')->postJson("/api/profile/{$profile->username}/view")->assertOk();
    }

    private function viewers(?User $as = null, string $query = '')
    {
        return $this->actingAs($as ?? $this->owner, 'api')->getJson('/api/profile-viewers'.$query)->assertOk();
    }

    public function test_opening_a_profile_records_one_view_per_viewer_per_day(): void
    {
        $viewer = $this->person();

        $this->visit($viewer);
        $this->visit($viewer);
        $this->visit($this->owner); // your own visits never count

        $this->assertSame(1, UserProfileView::count());
        $this->assertDatabaseHas('user_profile_views', [
            'profile_user_id' => $this->owner->id,
            'viewer_id' => $viewer->id,
            'view_count' => 2,
        ]);
    }

    public function test_loading_profile_data_alone_is_not_a_view(): void
    {
        Notification::fake();
        $viewer = $this->person();

        // Post menus, cache refreshes and prefetching load profile data without a visit.
        $this->actingAs($viewer, 'api')->getJson("/api/profile/{$this->owner->username}")->assertOk();

        $this->assertSame(0, UserProfileView::count());
        Notification::assertNothingSent();
    }

    public function test_a_view_of_a_missing_or_blocked_profile_is_refused(): void
    {
        $viewer = $this->person();
        UserBlock::create(['blocker_id' => $this->owner->id, 'blocked_id' => $viewer->id]);

        $this->actingAs($viewer, 'api')->postJson('/api/profile/nobody-here/view')->assertNotFound();
        $this->actingAs($viewer, 'api')->postJson("/api/profile/{$this->owner->username}/view");

        $this->assertSame(0, UserProfileView::count());
    }

    public function test_a_member_without_the_plan_feature_sees_the_count_but_not_who(): void
    {
        $this->visit($this->person());
        $this->visit($this->person());

        $data = $this->viewers()->json('data');

        $this->assertSame(2, $data['total_viewers']);
        $this->assertFalse($data['can_view_viewers']);
        $this->assertSame([], $data['viewers']);
        $this->assertFalse($data['has_more']);
        // Without the plan: the last 7 days only, no other period to choose.
        $this->assertSame(7, $data['period_days']);
        $this->assertSame([7], $data['period_options']);
        $this->assertSame(7, $this->viewers(null, '?days=90')->json('data.period_days'));
    }

    public function test_a_member_on_a_plan_with_profile_insights_sees_who_viewed_newest_first(): void
    {
        $this->subscribe($this->owner);
        $first = $this->person();
        $second = $this->person();

        $this->travel(-2)->hours();
        $this->visit($first);
        $this->travelBack();
        $this->visit($second);

        $data = $this->viewers()->json('data');

        $this->assertTrue($data['can_view_viewers']);
        $this->assertSame(2, $data['total_viewers']);
        $this->assertSame([$second->id, $first->id], array_column($data['viewers'], 'id'));
        $this->assertSame($second->username, $data['viewers'][0]['username']);
        $this->assertArrayHasKey('viewed_at', $data['viewers'][0]);
        $this->assertArrayHasKey('has_verified_badge', $data['viewers'][0]);
        $this->assertFalse($data['viewers'][0]['is_connected']);
    }

    public function test_a_viewer_who_came_back_on_another_day_is_listed_once_with_the_latest_visit(): void
    {
        $this->subscribe($this->owner);
        $viewer = $this->person();

        $this->travel(-3)->days();
        $this->visit($viewer);
        $this->travelBack();
        $this->visit($viewer);

        $data = $this->viewers()->json('data');

        $this->assertSame(2, UserProfileView::count());
        $this->assertSame(1, $data['total_viewers']);
        $this->assertCount(1, $data['viewers']);
        $this->assertTrue(now()->subMinute()->lessThan($data['viewers'][0]['viewed_at']));
    }

    public function test_a_plan_without_the_feature_or_an_expired_plan_does_not_unlock_names(): void
    {
        $this->subscribe($this->owner, features: []);
        $this->visit($this->person());

        $this->assertFalse($this->viewers()->json('data.can_view_viewers'));

        $lapsed = $this->person();
        $this->subscribe($lapsed, periodEnd: '-1 day');
        $this->visit($this->person(), $lapsed);

        $data = $this->viewers($lapsed)->json('data');
        $this->assertFalse($data['can_view_viewers']);
        $this->assertSame(1, $data['total_viewers']);
    }

    public function test_admins_blocked_suspended_and_old_visits_are_left_out(): void
    {
        $this->subscribe($this->owner);
        $kept = $this->person();
        $admin = $this->person('admin');
        $blocked = $this->person();
        $suspended = $this->person();
        $old = $this->person();

        $this->visit($kept);
        // Admins cannot open member profiles through this API; a stray row must still be hidden.
        app(ProfileViews::class)->record($admin, $this->owner);
        $this->assertDatabaseMissing('user_profile_views', ['viewer_id' => $admin->id]);
        UserProfileView::create([
            'profile_user_id' => $this->owner->id, 'viewer_id' => $admin->id,
            'viewed_on' => now()->toDateString(), 'last_viewed_at' => now(),
        ]);
        $this->visit($blocked);
        $this->visit($suspended);
        $this->travel(-91)->days();
        $this->visit($old);
        $this->travelBack();

        UserBlock::create(['blocker_id' => $this->owner->id, 'blocked_id' => $blocked->id]);
        $suspended->forceFill(['is_suspended' => true])->save();

        $data = $this->viewers()->json('data');

        $this->assertSame(1, $data['total_viewers']);
        $this->assertSame([$kept->id], array_column($data['viewers'], 'id'));
    }

    public function test_viewers_are_paginated(): void
    {
        $this->subscribe($this->owner);

        foreach (range(1, 3) as $i) {
            $this->visit($this->person());
        }

        $first = $this->viewers(query: '?per_page=2')->json('data');
        $second = $this->viewers(query: '?per_page=2&page=2')->json('data');

        $this->assertCount(2, $first['viewers']);
        $this->assertTrue($first['has_more']);
        $this->assertCount(1, $second['viewers']);
        $this->assertFalse($second['has_more']);
        $this->assertSame([], array_intersect(array_column($first['viewers'], 'id'), array_column($second['viewers'], 'id')));
    }

    public function test_private_and_headline_only_viewers_are_listed_anonymously(): void
    {
        $this->subscribe($this->owner);
        $private = $this->person();
        $semi = $this->person();
        $semi->update(['title' => 'Clinical Psychologist']);
        $this->browseAs($private, ProfileViews::MODE_PRIVATE);
        $this->browseAs($semi, ProfileViews::MODE_SEMI_PRIVATE);

        $this->visit($private);
        $this->visit($semi);

        $data = $this->viewers()->json('data');
        $rows = collect($data['viewers'])->keyBy('mode');

        $this->assertSame(2, $data['total_viewers']);
        $this->assertTrue($rows['private']['is_anonymous']);
        $this->assertSame('Anonymous Mind Unite member', $rows['private']['name']);
        $this->assertSame('Clinical Psychologist', $rows['semi_private']['title']);

        foreach ($data['viewers'] as $row) {
            $this->assertArrayNotHasKey('id', $row);
            $this->assertArrayNotHasKey('username', $row);
            $this->assertArrayNotHasKey('profile_image_url', $row);
        }
    }

    public function test_switching_back_to_public_never_unmasks_an_earlier_private_visit(): void
    {
        $this->subscribe($this->owner);
        $viewer = $this->person();
        $this->browseAs($viewer, ProfileViews::MODE_PRIVATE);

        $this->travel(-2)->days();
        $this->visit($viewer);
        $this->travelBack();
        $this->browseAs($viewer, ProfileViews::MODE_FULL);
        $this->visit($viewer);

        $rows = collect($this->viewers()->json('data.viewers'));

        $this->assertCount(2, $rows);
        $this->assertSame([false, true], $rows->pluck('is_anonymous')->all());
        $this->assertSame($viewer->id, $rows->first()['id']);
    }

    public function test_the_viewing_mode_is_saved_from_privacy_settings(): void
    {
        $this->actingAs($this->owner, 'api')
            ->patchJson('/api/user/privacy-settings', ['profile_viewing_mode' => 'private'])
            ->assertOk();

        $this->assertSame('private', $this->owner->profile()->value('profile_viewing_mode'));

        $this->actingAs($this->owner, 'api')
            ->patchJson('/api/user/privacy-settings', ['profile_viewing_mode' => 'invisible'])
            ->assertUnprocessable();
    }

    public function test_an_owner_on_a_plan_is_told_who_viewed_once_a_day(): void
    {
        Notification::fake();
        $this->subscribe($this->owner);
        $viewer = $this->person();

        $this->visit($viewer);
        $this->visit($viewer);

        Notification::assertSentToTimes($this->owner, ProfileViewedNotification::class, 1);
        Notification::assertSentTo($this->owner, ProfileViewedNotification::class, function (ProfileViewedNotification $notification) use ($viewer): bool {
            $data = $notification->toArray($this->owner);

            return $data['sender_id'] === $viewer->id
                && $data['is_anonymous'] === false
                && $data['action_url'] === '/mu/profile-viewers';
        });
    }

    public function test_an_owner_without_the_plan_gets_one_anonymous_teaser_a_day(): void
    {
        Notification::fake();

        $this->visit($this->person());
        $this->visit($this->person());

        Notification::assertSentToTimes($this->owner, ProfileViewedNotification::class, 1);
        Notification::assertSentTo($this->owner, ProfileViewedNotification::class, function (ProfileViewedNotification $notification): bool {
            $data = $notification->toArray($this->owner);

            return $data['is_anonymous'] === true
                && $data['sender_id'] === null
                && $data['sender_username'] === null
                && $data['sender_name'] === 'Someone';
        });
    }

    public function test_a_private_viewer_stays_anonymous_in_the_notification(): void
    {
        Notification::fake();
        $this->subscribe($this->owner);
        $viewer = $this->person();
        $this->browseAs($viewer, ProfileViews::MODE_PRIVATE);

        $this->visit($viewer);

        Notification::assertSentTo($this->owner, ProfileViewedNotification::class, function (ProfileViewedNotification $notification): bool {
            $data = $notification->toArray($this->owner);

            return $data['is_anonymous'] === true && $data['sender_id'] === null;
        });
    }

    public function test_an_owner_on_a_plan_hears_about_every_new_viewer_even_private_ones(): void
    {
        Notification::fake();
        $this->subscribe($this->owner);
        $private = $this->person();
        $semi = $this->person();
        $this->browseAs($private, ProfileViews::MODE_PRIVATE);
        $this->browseAs($semi, ProfileViews::MODE_SEMI_PRIVATE);

        $this->visit($private);
        $this->visit($semi);
        $this->visit($this->person());

        Notification::assertSentToTimes($this->owner, ProfileViewedNotification::class, 3);
    }

    public function test_the_weekly_digest_reports_last_monday_to_sunday_once_per_week(): void
    {
        Notification::fake();
        [$alice, $bob, $carol, $dave] = [$this->person(), $this->person(), $this->person(), $this->person()];
        $quiet = $this->person();

        $this->travelTo('2026-12-20 23:30:00'); // Sunday of the week before: not reported
        $this->visit($dave);
        $this->travelTo('2026-12-21 00:10:00'); // Monday: first day of the reported week
        $this->visit($alice);
        $this->travelTo('2026-12-27 23:50:00'); // Sunday: last day of it
        $this->visit($alice);
        $this->visit($bob);
        $this->travelTo('2026-12-28 08:00:00'); // Monday morning: already the new week
        $this->visit($carol);

        $this->travelTo('2026-12-28 14:00:00'); // when the schedule runs (Monday 9:00 New York)
        $this->artisan('profile-views:send-weekly-digest')->assertSuccessful();
        $this->artisan('profile-views:send-weekly-digest')->assertSuccessful();

        Notification::assertSentToTimes($this->owner, ProfileViewsDigestNotification::class, 1);
        Notification::assertSentTo($this->owner, ProfileViewsDigestNotification::class, fn (ProfileViewsDigestNotification $notification): bool => $notification->viewerCount === 2);
        Notification::assertNotSentTo($quiet, ProfileViewsDigestNotification::class);

        // The digest's number is the chart's bar for that week (the 90-day chart of a plan).
        $this->subscribe($this->owner);
        $weeks = $this->viewers()->json('data.weekly_viewers');
        $this->assertSame(['2026-12-21', '2026-12-27', 2], array_values($weeks[11]));
        $this->assertSame(['2026-12-28', '2027-01-03', 1], array_values($weeks[12]));
    }

    public function test_the_90_day_view_charts_viewers_per_week(): void
    {
        $this->subscribe($this->owner);
        $alice = $this->person();
        $bob = $this->person();
        $carol = $this->person();

        $this->travelTo('2026-12-10 12:00:00'); // Thursday, week of Dec 7
        $this->visit($alice);
        $this->travelTo('2026-12-27 12:00:00'); // Sunday, week of Dec 21
        $this->visit($bob);
        $this->travelTo('2026-12-28 12:00:00'); // Monday, this week
        $this->visit($alice);
        $this->travelTo('2026-12-30 12:00:00'); // Wednesday, this week (today)
        $this->visit($alice);
        $this->visit($carol);

        $weeks = $this->viewers()->json('data.weekly_viewers');
        $trend = $this->viewers()->json('data.trend');
        $this->assertSame('week', $trend['unit']);
        $this->assertSame(array_column($weeks, 'viewers'), array_column($trend['points'], 'viewers'));
        $this->assertSame('2026-12-28', $trend['points'][12]['start']);

        // 13 Monday–Sunday weeks; the last one is the current week, still running.
        $this->assertCount(13, $weeks);
        $this->assertSame('2026-10-05', $weeks[0]['week_start']);
        $this->assertSame('2026-12-28', $weeks[12]['week_start']);
        $this->assertSame('2027-01-03', $weeks[12]['week_end']);
        $this->assertSame(2, $weeks[12]['viewers']); // alice twice counts once, carol
        $this->assertSame(1, $weeks[11]['viewers']); // bob on the Sunday
        $this->assertSame(1, $weeks[9]['viewers']); // alice on Dec 10
        $this->assertSame(4, array_sum(array_column($weeks, 'viewers')));
        $this->assertNull($this->viewers(null, '?page=2')->json('data.weekly_viewers'));
        $this->assertNull($this->viewers(null, '?page=2')->json('data.trend'));
    }

    public function test_short_periods_chart_viewers_per_day_and_every_member_gets_a_chart(): void
    {
        $alice = $this->person();
        $bob = $this->person();

        $this->travelTo('2026-12-20 12:00:00'); // 10 days before "today": outside 7, inside 30
        $this->visit($bob);
        $this->travelTo('2026-12-28 12:00:00');
        $this->visit($alice);
        $this->travelTo('2026-12-30 09:00:00'); // today
        $this->visit($alice);
        $this->visit($bob);

        // A member without the plan: 7 daily bars, counts only.
        $trend = $this->viewers()->json('data.trend');
        $this->assertSame('day', $trend['unit']);
        $this->assertCount(7, $trend['points']);
        $this->assertSame('2026-12-24', $trend['points'][0]['start']);
        $this->assertSame(['start' => '2026-12-30', 'end' => '2026-12-30', 'viewers' => 2], $trend['points'][6]);
        $this->assertSame(1, $trend['points'][4]['viewers']);
        $this->assertNull($this->viewers()->json('data.weekly_viewers'));

        $this->subscribe($this->owner);
        $month = $this->viewers(null, '?days=30')->json('data');
        $this->assertSame(30, $month['period_days']);
        $this->assertSame([7, 30, 90], $month['period_options']);
        $this->assertCount(30, $month['trend']['points']);
        $this->assertSame(1, $month['trend']['points'][19]['viewers']); // bob on Dec 20
    }

    public function test_a_member_on_a_plan_picks_7_30_or_90_days(): void
    {
        $this->subscribe($this->owner);
        [$recent, $lastMonth, $older] = [$this->person(), $this->person(), $this->person()];

        $this->travel(-60)->days();
        $this->visit($older);
        $this->travelBack();
        $this->travel(-20)->days();
        $this->visit($lastMonth);
        $this->travelBack();
        $this->visit($recent);

        $ids = fn (string $query): array => array_column($this->viewers(null, $query)->json('data.viewers'), 'id');

        $this->assertSame(90, $this->viewers()->json('data.period_days')); // the longest by default
        $this->assertSame([$recent->id, $lastMonth->id, $older->id], $ids(''));
        $this->assertSame([$recent->id], $ids('?days=7'));
        $this->assertSame(1, $this->viewers(null, '?days=7')->json('data.total_viewers'));
        $this->assertSame([$recent->id, $lastMonth->id], $ids('?days=30'));
        $this->assertSame(2, $this->viewers(null, '?days=30')->json('data.total_viewers'));
        $this->assertSame(90, $this->viewers(null, '?days=365')->json('data.period_days')); // not offered
    }

    public function test_a_member_on_a_plan_sees_who_viewed_them_even_while_browsing_privately(): void
    {
        // LinkedIn's rule: Premium shows your viewers in any viewing mode.
        Notification::fake();
        $this->subscribe($this->owner);
        $this->browseAs($this->owner, ProfileViews::MODE_PRIVATE);
        $viewer = $this->person();

        $this->visit($viewer);

        $data = $this->viewers()->json('data');
        $this->assertTrue($data['can_view_viewers']);
        $this->assertSame('private', $data['viewing_mode']);
        $this->assertSame([7, 30, 90], $data['period_options']);
        $this->assertSame([$viewer->id], array_column($data['viewers'], 'id'));
        Notification::assertSentTo($this->owner, ProfileViewedNotification::class, fn (ProfileViewedNotification $notification): bool => $notification->sender['sender_id'] === $viewer->id);
    }

    public function test_visits_older_than_90_days_are_deleted_by_the_daily_prune(): void
    {
        $recent = $this->person();
        $old = $this->person();

        $this->travel(-90)->days();
        $this->visit($recent);
        $this->travelBack();
        $this->travel(-91)->days();
        $this->visit($old);
        $this->travelBack();

        $this->artisan('model:prune', ['--model' => [UserProfileView::class]])->assertSuccessful();

        $this->assertDatabaseHas('user_profile_views', ['viewer_id' => $recent->id]);
        $this->assertDatabaseMissing('user_profile_views', ['viewer_id' => $old->id]);
    }
}
