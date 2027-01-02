<?php

declare(strict_types=1);

namespace App\Services\Account;

use App\Jobs\CleanupUserFiles;
use App\Models\DeletedAccountLog;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Security\SecurityAuditService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Permanently closes an account the way large social networks do: everything
 * that identifies the member or that they published is removed, while the
 * records other people depend on stay and show a generic "Mind Unite member":
 *
 * Removed: profile, photos, posts, comments, replies, likes, connections,
 * follows, blocks, group memberships, job applications, preferences,
 * sign-in data, devices, appeals, notifications and the deletion request.
 *
 * Handed to the platform account (ContentOwnershipService), for an admin to
 * give to a new owner: groups, company pages and personal publications.
 *
 * Kept, attributed to the anonymous member: messages already delivered to
 * other people, payments and subscriptions (financial record keeping),
 * reports and moderation history (safety audit trail).
 */
class AccountPurgeService
{
    /** Days between the deletion request and the purge. */
    public const GRACE_DAYS = 30;

    public const ANONYMOUS_FIRST_NAME = 'Mind Unite';

    public const ANONYMOUS_LAST_NAME = 'Member';

    /** Rows owned by the member: table => column. */
    private const OWNED_ROWS = [
        'post_likes' => 'user_id',
        'comment_likes' => 'user_id',
        'reply_likes' => 'user_id',
        'publication_likes' => 'user_id',
        'publication_views' => 'user_id',
        'industry_job_post_likes' => 'user_id',
        'industry_job_post_saves' => 'user_id',
        'industry_job_post_views' => 'user_id',
        'industry_product_likes' => 'user_id',
        'industry_product_views' => 'user_id',
        'industry_profile_views' => 'user_id',
        'industry_follows' => 'user_id',
        'industry_job_applications' => 'applicant_id',
        'message_reactions' => 'user_id',
        'industry_message_reactions' => 'user_id',
        'group_users' => 'user_id',
        'user_job_preferences' => 'user_id',
        'educations' => 'user_id',
        'experiences' => 'user_id',
        'social_accounts' => 'user_id',
        'fcm_tokens' => 'user_id',
        'otps' => 'user_id',
        'refresh_tokens' => 'user_id',
        'login_activities' => 'user_id',
        'moderation_appeals' => 'user_id',
        'user_profiles' => 'user_id',
    ];

    /** Rows that link the member to another person: table => [columns]. */
    private const RELATIONSHIP_ROWS = [
        'connections' => ['sender_id', 'receiver_id'],
        'user_follows' => ['follower_id', 'following_id'],
        'user_blocks' => ['blocker_id', 'blocked_id'],
        'user_profile_views' => ['viewer_id', 'profile_user_id'],
        'group_invitations' => ['inviter_id', 'invited_user_id'],
    ];

    public function __construct(
        private readonly AccountClosureBillingService $billing,
        private readonly SecurityAuditService $audit,
        private readonly ContentOwnershipService $ownership,
    ) {}

    /**
     * Closed accounts whose grace period has ended and that are not purged yet.
     */
    public function dueQuery(): Builder
    {
        return User::onlyTrashed()
            ->whereNull('purged_at')
            ->where(function ($query): void {
                $query->whereIn('id', DeletedAccountLog::query()
                    ->select('user_id')
                    ->where('permanent_delete_at', '<=', now()))
                    ->orWhere(function ($fallback): void {
                        // Closed before deletion requests were logged.
                        $fallback->whereNotIn('id', DeletedAccountLog::query()->select('user_id'))
                            ->where('deleted_at', '<=', now()->subDays(self::GRACE_DAYS));
                    });
            });
    }

    /**
     * Anonymise one closed account. Safe to run twice: a purged account is skipped.
     *
     * @throws RuntimeException when the account is still live or billing could not be stopped
     */
    public function purge(User $user, string $trigger, ?User $actor = null): bool
    {
        $user = User::withTrashed()->findOrFail($user->id);

        if ($user->purged_at !== null) {
            return false;
        }

        if (! $user->trashed()) {
            throw new RuntimeException("User {$user->id} is not closed; refusing to purge a live account.");
        }

        if ($user->hasRole('admin')) {
            throw new RuntimeException("User {$user->id} is an admin; admin accounts are never purged automatically.");
        }

        // Billing first: if a renewal cannot be stopped, leave the account for the next run.
        $this->stopStripeRenewals($user);

        $files = $this->collectFiles($user);

        DB::transaction(function () use ($user, $actor): void {
            $this->deleteContent($user);
            $this->ownership->handOverToPlatform($user, $actor);

            foreach (self::OWNED_ROWS as $table => $column) {
                DB::table($table)->where($column, $user->id)->delete();
            }

            foreach (self::RELATIONSHIP_ROWS as $table => $columns) {
                DB::table($table)->where(function ($query) use ($columns, $user): void {
                    foreach ($columns as $column) {
                        $query->orWhere($column, $user->id);
                    }
                })->delete();
            }

            DB::table('notifications')
                ->where('notifiable_type', $user->getMorphClass())
                ->where('notifiable_id', $user->id)
                ->delete();

            DeletedAccountLog::query()->where('user_id', $user->id)->delete();

            $this->anonymise($user);
        });

        if ($files !== []) {
            CleanupUserFiles::dispatch(array_values(array_unique($files)))->afterCommit();
        }

        $this->audit->log($actor, 'account.purged', [
            'user_id' => $user->id,
            'trigger' => $trigger,
        ], 'warning');

        return true;
    }

    private function stopStripeRenewals(User $user): void
    {
        $this->billing->stopRenewals($user);

        $stillRenewing = Subscription::query()
            ->where('user_id', $user->id)
            ->where('platform', 'stripe')
            ->whereNotNull('provider_subscription_id')
            ->where(function ($query): void {
                $query->whereIn('status', AccountClosureBillingService::UNPAID_STATUSES)
                    ->orWhere(fn ($renewing) => $renewing->whereIn('status', ['active', 'trialing'])->where('cancel_at_period_end', false));
            })
            ->exists();

        if ($stillRenewing) {
            throw new RuntimeException("User {$user->id} still has a renewing Stripe subscription; purge postponed.");
        }
    }

    /**
     * Storage paths of everything the member uploaded.
     *
     * @return list<string>
     */
    private function collectFiles(User $user): array
    {
        $postIds = DB::table('posts')->where('user_id', $user->id)->pluck('id');

        return array_values(array_filter([
            $user->profile_image,
            $user->cover_image,
            ...DB::table('post_media')->whereIn('post_id', $postIds)->pluck('file_path')->all(),
            ...DB::table('comments')->where('user_id', $user->id)->whereNotNull('image')->pluck('image')->all(),
            ...DB::table('replies')->where('user_id', $user->id)->whereNotNull('image')->pluck('image')->all(),
            // CVs (private disk; CleanupUserFiles removes them there too); their application rows are deleted below.
            ...DB::table('industry_job_applications')->where('applicant_id', $user->id)->whereNotNull('resume_path')->pluck('resume_path')->all(),
            // The other files sent with those applications (the first one is the CV above).
            ...DB::table('industry_job_application_attachments')
                ->whereIn('application_id', DB::table('industry_job_applications')->where('applicant_id', $user->id)->select('id'))
                ->pluck('path')->all(),
        ], fn ($path): bool => is_string($path) && $path !== '' && ! Str::startsWith($path, ['http://', 'https://'])));
    }

    /**
     * Posts, comments and replies the member wrote. Their media, likes and the
     * replies under them go with them through the database's cascades.
     */
    private function deleteContent(User $user): void
    {
        DB::table('replies')->where('user_id', $user->id)->delete();
        DB::table('comments')->where('user_id', $user->id)->delete();
        DB::table('posts')->where('user_id', $user->id)->delete();
    }

    private function anonymise(User $user): void
    {
        $user->forceFill([
            'first_name' => self::ANONYMOUS_FIRST_NAME,
            'last_name' => self::ANONYMOUS_LAST_NAME,
            'username' => null,
            'title' => null,
            // Frees the address so the person can sign up again later.
            'email' => "deleted-{$user->id}@deleted.invalid",
            'mobile' => null,
            'password' => Str::random(64),
            'has_password' => false,
            'is_verified' => false,
            'email_verified_at' => null,
            'remember_token' => null,
            'two_factor_secret' => null,
            'two_factor_confirmed_at' => null,
            'two_factor_recovery_codes' => null,
            'recovery_email' => null,
            'recovery_email_verified_at' => null,
            'profile_image' => null,
            'cover_image' => null,
            'suspension_reason' => null,
            'purged_at' => now(),
        ])->saveQuietly();
    }
}
