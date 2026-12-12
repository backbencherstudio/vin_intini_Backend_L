<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EmailChangeRequest;
use App\Models\User;
use App\Notifications\AdminAccountAlertNotification;
use App\Notifications\EmailChangeNoticeNotification;
use App\Services\Auth\UserSessionRevoker;
use App\Services\Billing\StripeService;
use App\Services\Security\SecurityAuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Finishes an email change an admin started, from the link sent to the new
 * address. Public: the token in the link is the proof.
 */
class EmailChangeController extends Controller
{
    public function confirm(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'size:64'],
        ]);

        $outcome = DB::transaction(function () use ($validated) {
            $change = EmailChangeRequest::query()
                ->where('token_hash', EmailChangeRequest::hashToken($validated['token']))
                ->lockForUpdate()
                ->first();

            if (! $change || $change->cancelled_at !== null) {
                return [410, 'This link is no longer valid. Ask Mind Unite support for a new one.'];
            }

            if ($change->confirmed_at !== null) {
                return [409, 'This email was already confirmed. Sign in with '.$change->new_email.'.'];
            }

            if ($change->expires_at->isPast()) {
                return [410, 'This link has expired. Ask Mind Unite support for a new one.'];
            }

            /** @var User|null $user */
            $user = User::query()->lockForUpdate()->find($change->user_id);
            if (! $user) {
                return [410, 'This account is no longer active.'];
            }

            $taken = User::withTrashed()
                ->where('id', '!=', $user->id)
                ->whereRaw('LOWER(email) = ?', [strtolower($change->new_email)])
                ->exists();
            if ($taken) {
                $change->update(['cancelled_at' => now()]);

                return [409, 'Another account now uses this email, so the change was stopped. Contact Mind Unite support.'];
            }

            $oldEmail = $user->email;

            $user->forceFill([
                'email' => $change->new_email,
                'email_verified_at' => now(),
                'is_verified' => true,
            ])->save();

            $change->update(['confirmed_at' => now()]);
            DB::table('password_reset_tokens')->whereIn('email', [$oldEmail, $change->new_email])->delete();

            return [200, $user, $oldEmail, $change];
        });

        if ($outcome[0] !== 200) {
            return response()->json(['success' => false, 'message' => $outcome[1]], $outcome[0]);
        }

        [, $user, $oldEmail, $change] = $outcome;

        // Sessions were opened under the old address; everyone signs in again.
        app(UserSessionRevoker::class)->revokeAll($user->id);

        Notification::route('mail', $oldEmail)->notify(new EmailChangeNoticeNotification(
            EmailChangeNoticeNotification::COMPLETED,
            trim((string) $user->first_name),
            $user->email,
        ));

        $this->syncBillingEmail($user);
        $this->alertAdmins($user, $oldEmail);

        app(SecurityAuditService::class)->log($user, 'account.email_changed', [
            'old_email' => $oldEmail,
            'new_email' => $user->email,
            'requested_by' => $change->requested_by,
        ], 'warning', $request);

        return response()->json([
            'success' => true,
            'message' => 'Your email is now '.$user->email.'. Sign in with it to continue.',
            'data' => ['email' => $user->email],
        ]);
    }

    /** Bell alert for the admin team, so a finished change never goes unnoticed. */
    private function alertAdmins(User $user, string $oldEmail): void
    {
        try {
            $admins = User::query()
                ->whereHas('roles', fn ($q) => $q->where('name', 'admin'))
                ->where('is_suspended', false)
                ->get();

            if ($admins->isEmpty()) {
                return;
            }

            $name = trim($user->first_name.' '.$user->last_name) ?: $user->email;

            Notification::send($admins, new AdminAccountAlertNotification(
                event: AdminAccountAlertNotification::EVENT_EMAIL_CHANGED,
                title: 'Email change confirmed',
                body: "{$name} confirmed their new email: {$oldEmail} → {$user->email}.",
                actionUrl: "/dashboard/user-management/users/{$user->id}",
                details: [
                    'subject_user_id' => $user->id,
                    'old_email' => $oldEmail,
                    'new_email' => $user->email,
                ],
            ));
        } catch (\Throwable $e) {
            // The email already changed; a failed alert must not undo or hide that.
            report($e);
        }
    }

    /** Receipts should go to the new address too. A Stripe outage must not undo the change. */
    private function syncBillingEmail(User $user): void
    {
        if (! $user->stripe_customer_id || ! config('services.stripe.secret')) {
            return;
        }

        try {
            app(StripeService::class)->updateCustomerEmail($user->stripe_customer_id, $user->email);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
