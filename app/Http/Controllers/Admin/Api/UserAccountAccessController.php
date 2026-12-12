<?php

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Models\EmailChangeRequest;
use App\Models\User;
use App\Notifications\AdminPasswordResetNotification;
use App\Notifications\EmailChangeConfirmNotification;
use App\Notifications\EmailChangeNoticeNotification;
use App\Services\Auth\UserSessionRevoker;
use App\Services\Security\SecurityAuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Account recovery tools for support staff. An admin never sees or sets a
 * member's password and never changes an email outright: the member finishes
 * every change from their own inbox, and every action is written to the
 * security audit log.
 */
class UserAccountAccessController extends Controller
{
    public const RESET_LINK_MINUTES = 60;

    public const EMAIL_CHANGE_HOURS = 48;

    /** Seconds before the same email can be sent to the same person again. */
    private const RESEND_COOLDOWN_SECONDS = 120;

    public function __construct(
        private readonly UserSessionRevoker $sessions,
        private readonly SecurityAuditService $audit,
    ) {}

    /**
     * Email the member a one-time link to choose a new password.
     */
    public function sendPasswordReset(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'sign_out_everywhere' => ['sometimes', 'boolean'],
        ]);

        $user = $this->findMember($id);

        if ($user->is_suspended) {
            return $this->fail('This account is suspended. Restore it before sending a reset link.', 422);
        }

        if ($response = $this->cooldown("admin:password-reset:{$user->id}", 'A reset link')) {
            return $response;
        }

        $token = Str::random(64);
        $expiresAt = now()->addMinutes(self::RESET_LINK_MINUTES);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $user->email],
            ['token' => Hash::make($token), 'created_at' => now(), 'expires_at' => $expiresAt],
        );

        $url = $this->frontendUrl('/forgot-password/reset-password').'?'.http_build_query([
            'email' => $user->email,
            'token' => $token,
        ]);

        $user->notify(new AdminPasswordResetNotification($url, self::RESET_LINK_MINUTES));

        $signedOut = ! empty($validated['sign_out_everywhere']) ? $this->sessions->revokeAll($user->id) : null;

        $this->audit->log($request->user(), 'admin.user.password_reset_sent', [
            'target_user_id' => $user->id,
            'signed_out_sessions' => $signedOut,
        ], 'warning', $request);

        return response()->json([
            'success' => true,
            'message' => 'Reset link sent to '.$user->email.'.'
                .($signedOut !== null ? ' Signed out of '.$this->sessionCount($signedOut).'.' : ''),
            'data' => ['expires_at' => $expiresAt->toIso8601String(), 'signed_out_sessions' => $signedOut],
        ]);
    }

    /**
     * End every session the member has, on every device.
     */
    public function signOutEverywhere(Request $request, int $id): JsonResponse
    {
        $user = $this->findMember($id);
        $ended = $this->sessions->revokeAll($user->id);

        $this->audit->log($request->user(), 'admin.user.signed_out_everywhere', [
            'target_user_id' => $user->id,
            'signed_out_sessions' => $ended,
        ], 'warning', $request);

        return response()->json([
            'success' => true,
            'message' => $ended > 0
                ? 'Signed out of '.$this->sessionCount($ended).'.'
                : 'There were no active sessions. Any saved sign-ins have been cleared.',
            'data' => ['signed_out_sessions' => $ended],
        ]);
    }

    /**
     * Start moving the account to a new email. Nothing changes until the new
     * address confirms; the current address is told either way.
     */
    public function requestEmailChange(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'reason' => ['required', 'string', 'min:'.UserManagementController::MIN_SUSPENSION_REASON_LENGTH, 'max:1000'],
        ]);

        $user = $this->findMember($id);
        $newEmail = Str::lower(trim($validated['email']));

        if ($newEmail === Str::lower((string) $user->email)) {
            return $this->fail('This is already the account email.', 422, 'email');
        }

        if (User::withTrashed()->whereRaw('LOWER(email) = ?', [$newEmail])->exists()) {
            return $this->fail('Another account already uses this email.', 422, 'email');
        }

        $takenByOther = EmailChangeRequest::query()->pending()
            ->where('user_id', '!=', $user->id)
            ->whereRaw('LOWER(new_email) = ?', [$newEmail])
            ->exists();
        if ($takenByOther) {
            return $this->fail('This email is waiting to be confirmed for another account.', 422, 'email');
        }

        if ($response = $this->cooldown("admin:email-change:{$user->id}", 'An email change')) {
            return $response;
        }

        $token = Str::random(64);

        $change = DB::transaction(function () use ($user, $newEmail, $token, $request): EmailChangeRequest {
            // Only the newest request counts; older links stop working.
            EmailChangeRequest::query()->pending()->where('user_id', $user->id)->update(['cancelled_at' => now()]);

            return EmailChangeRequest::create([
                'user_id' => $user->id,
                'old_email' => $user->email,
                'new_email' => $newEmail,
                'token_hash' => EmailChangeRequest::hashToken($token),
                'requested_by' => $request->user()?->id,
                'expires_at' => now()->addHours(self::EMAIL_CHANGE_HOURS),
            ]);
        });

        $firstName = trim((string) $user->first_name);
        $confirmUrl = $this->frontendUrl('/confirm-email-change').'?'.http_build_query(['token' => $token]);

        Notification::route('mail', $newEmail)
            ->notify(new EmailChangeConfirmNotification($firstName, $confirmUrl, self::EMAIL_CHANGE_HOURS));
        $user->notify(new EmailChangeNoticeNotification(EmailChangeNoticeNotification::STARTED, $firstName, $newEmail));

        $this->audit->log($request->user(), 'admin.user.email_change_requested', [
            'target_user_id' => $user->id,
            'old_email' => $user->email,
            'new_email' => $newEmail,
            'reason' => $validated['reason'],
        ], 'warning', $request);

        return response()->json([
            'success' => true,
            'message' => "Confirmation link sent to {$newEmail}. The email changes once it is confirmed.",
            'data' => ['pending_email_change' => self::presentPending($change)],
        ]);
    }

    /**
     * Withdraw an email change that has not been confirmed yet.
     */
    public function cancelEmailChange(Request $request, int $id): JsonResponse
    {
        $user = $this->findMember($id);

        $cancelled = EmailChangeRequest::query()->pending()->where('user_id', $user->id)->update(['cancelled_at' => now()]);

        if ($cancelled === 0) {
            return $this->fail('There is no email change waiting for this account.', 404);
        }

        Cache::forget("admin:email-change:{$user->id}");

        $this->audit->log($request->user(), 'admin.user.email_change_cancelled', [
            'target_user_id' => $user->id,
        ], 'info', $request);

        return response()->json(['success' => true, 'message' => 'The email change was cancelled.']);
    }

    /**
     * @return array{new_email: string, requested_at: ?string, expires_at: string}
     */
    public static function presentPending(EmailChangeRequest $change): array
    {
        return [
            'new_email' => $change->new_email,
            'requested_at' => $change->created_at?->toIso8601String(),
            'expires_at' => $change->expires_at->toIso8601String(),
        ];
    }

    private function findMember(int $id): User
    {
        /** @var User $user */
        $user = User::query()->findOrFail($id);

        if ($user->hasRole('admin')) {
            abort($this->fail('Admin accounts cannot be changed here.', 403));
        }

        return $user;
    }

    /**
     * Cache::add is atomic, so a double click cannot send two emails.
     */
    private function cooldown(string $key, string $what): ?JsonResponse
    {
        if (Cache::add($key, now()->toIso8601String(), now()->addSeconds(self::RESEND_COOLDOWN_SECONDS))) {
            return null;
        }

        return $this->fail("{$what} was sent a moment ago. Wait two minutes before sending another.", 429);
    }

    private function sessionCount(int $count): string
    {
        return $count.' '.Str::plural('session', $count);
    }

    private function frontendUrl(string $path): string
    {
        return rtrim((string) config('app.frontend_url'), '/').$path;
    }

    private function fail(string $message, int $status, ?string $field = null): JsonResponse
    {
        return response()->json(array_filter([
            'success' => false,
            'message' => $message,
            'errors' => $field ? [$field => [$message]] : null,
        ], fn ($value) => $value !== null), $status);
    }
}
