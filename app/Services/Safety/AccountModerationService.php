<?php

declare(strict_types=1);

namespace App\Services\Safety;

use App\Models\LoginActivity;
use App\Models\User;
use App\Notifications\AccountStatusChangedNotification;
use App\Services\Security\SecurityAuditService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Log;

/**
 * Single place for suspending and reactivating member accounts, whether from
 * User Management or a safety report: records the reason, signs the member
 * out everywhere, writes the audit trail and emails the member.
 */
class AccountModerationService
{
    public function __construct(
        protected SecurityAuditService $auditService,
    ) {}

    public function canBeSuspended(User $user): bool
    {
        return ! $user->hasRole('admin') && $user->email !== 'admin@gmail.com';
    }

    /**
     * @param  array<string, mixed>  $context  Extra audit details (e.g. the report that led to it).
     * @return bool Whether the account state changed.
     */
    public function suspend(User $user, ?User $admin, ?string $reason = null, array $context = []): bool
    {
        if (! $this->canBeSuspended($user)) {
            throw new HttpResponseException(response()->json([
                'success' => false,
                'message' => 'Admin accounts cannot be suspended.',
            ], 403));
        }

        if ($user->is_suspended) {
            return false;
        }

        $reason = $this->clean($reason);

        $user->forceFill([
            'is_suspended' => true,
            'suspended_at' => now(),
            'suspension_reason' => $reason,
        ])->save();

        LoginActivity::where('user_id', $user->id)->update(['is_active' => false]);

        $this->auditService->log($admin, 'admin.user.suspended', [
            'user_id' => $user->id,
            'reason' => $reason,
            ...$context,
        ], 'warning');

        $this->notify($user, new AccountStatusChangedNotification(true, $reason));

        return true;
    }

    /**
     * @return bool Whether the account state changed.
     */
    public function reactivate(User $user, ?User $admin): bool
    {
        if (! $user->is_suspended) {
            return false;
        }

        $user->forceFill([
            'is_suspended' => false,
            'suspended_at' => null,
            'suspension_reason' => null,
        ])->save();

        $this->auditService->log($admin, 'admin.user.reactivated', ['user_id' => $user->id]);

        $this->notify($user, new AccountStatusChangedNotification(false));

        return true;
    }

    private function notify(User $user, AccountStatusChangedNotification $notification): void
    {
        try {
            $user->notify($notification);
        } catch (\Throwable $e) {
            // A mail outage must never undo a completed moderation action.
            Log::warning('Failed to email member about account status change.', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function clean(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }
}
