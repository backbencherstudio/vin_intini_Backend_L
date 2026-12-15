<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\LogLoginJob;
use App\Jobs\SendLoginAlertEmailJob;
use App\Models\LoginActivity;
use App\Models\SecurityAuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/**
 * The daily model:prune run must delete only what has expired, and never the record a
 * security decision depends on.
 */
class DataRetentionPruningTest extends TestCase
{
    use RefreshDatabase;

    public function test_audit_logs_are_kept_60_days_or_a_year_for_warnings(): void
    {
        $user = User::factory()->create();
        $recentInfo = $this->auditLog($user, 'info', now()->subDays(30));
        $oldInfo = $this->auditLog($user, 'info', now()->subDays(61));
        $oldWarning = $this->auditLog($user, 'warning', now()->subDays(200));
        $expiredWarning = $this->auditLog($user, 'critical', now()->subYear()->subDay());

        $this->artisan('model:prune', ['--model' => [SecurityAuditLog::class]])->assertSuccessful();

        $this->assertDatabaseHas('security_audit_logs', ['id' => $recentInfo->id]);
        $this->assertDatabaseHas('security_audit_logs', ['id' => $oldWarning->id]);
        $this->assertDatabaseMissing('security_audit_logs', ['id' => $oldInfo->id]);
        $this->assertDatabaseMissing('security_audit_logs', ['id' => $expiredWarning->id]);
    }

    public function test_old_inactive_logins_are_pruned_but_each_member_keeps_the_latest(): void
    {
        $member = User::factory()->create();
        $other = User::factory()->create();
        $oldest = $this->login($member, now()->subMonths(6));
        $latest = $this->login($member, now()->subMonths(4));
        $stillActive = $this->login($other, now()->subMonths(5), active: true);
        $recent = $this->login($other, now()->subDays(10));

        $this->artisan('model:prune', ['--model' => [LoginActivity::class]])->assertSuccessful();

        $this->assertDatabaseMissing('login_activities', ['id' => $oldest->id]);
        $this->assertDatabaseHas('login_activities', ['id' => $latest->id]);
        $this->assertDatabaseHas('login_activities', ['id' => $stillActive->id]);
        $this->assertDatabaseHas('login_activities', ['id' => $recent->id]);
    }

    public function test_a_dormant_members_next_login_from_a_new_device_still_raises_an_alert(): void
    {
        Bus::fake([SendLoginAlertEmailJob::class]);
        $member = User::factory()->create();
        $this->login($member, now()->subMonths(8));
        $this->login($member, now()->subMonths(7));

        $this->artisan('model:prune', ['--model' => [LoginActivity::class]])->assertSuccessful();
        LogLoginJob::dispatchSync($member->id, '127.0.0.1', 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0', 'jti-new', 'Successful', null, null, 'new-device-hash');

        $newLogin = LoginActivity::where('user_id', $member->id)->latest('id')->first();
        $this->assertFalse($newLogin->is_trusted);
        Bus::assertDispatched(SendLoginAlertEmailJob::class);
    }

    private function auditLog(User $user, string $severity, Carbon $at): SecurityAuditLog
    {
        return SecurityAuditLog::create(['user_id' => $user->id, 'event' => 'login_success', 'severity' => $severity, 'created_at' => $at]);
    }

    private function login(User $user, Carbon $at, bool $active = false): LoginActivity
    {
        $activity = LoginActivity::create([
            'user_id' => $user->id,
            'token_id' => 'jti-'.$at->timestamp.'-'.$user->id,
            'device_token_hash' => 'old-device-hash',
            'device' => 'Windows',
            'browser' => 'Chrome',
            'ip_address' => '127.0.0.1',
            'location' => 'Unknown',
            'status' => 'Successful',
            'is_active' => $active,
            'is_trusted' => true,
            'is_resolved' => true,
            'login_at' => $at,
        ]);
        LoginActivity::whereKey($activity->id)->update(['created_at' => $at, 'updated_at' => $at]);

        return $activity;
    }
}
