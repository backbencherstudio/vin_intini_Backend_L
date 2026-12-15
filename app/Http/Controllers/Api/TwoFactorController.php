<?php

namespace App\Http\Controllers\Api;

use App\Enums\OtpType;
use App\Http\Controllers\Controller;
use App\Models\Otp;
use App\Models\User;
use App\Notifications\RecoveryOtpNotification;
use App\Services\Auth\ChallengeService;
use App\Services\Auth\OtpAttemptGuard;
use App\Services\Auth\SessionIssuanceService;
use App\Services\Security\SecurityAuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

class TwoFactorController extends Controller
{
    protected Google2FA $google2fa;

    public function __construct(
        protected SessionIssuanceService $sessionService,
        protected ChallengeService $challengeService,
        protected SecurityAuditService $auditService,
        protected OtpAttemptGuard $otpGuard,
    ) {
        $this->google2fa = new Google2FA;
    }

    public function setup(Request $request): JsonResponse
    {
        $request->validate(['password' => 'required']);

        $user = auth('api')->user();

        if (! Hash::check($request->password, $user->password)) {
            return response()->json([
                'status' => false,
                'message' => 'Incorrect password. Please try again.',
            ], 403);
        }

        if (! $user->recovery_email_verified_at) {
            return response()->json([
                'status' => false,
                'message' => 'Please add and verify a recovery email before setting up Two-Factor Authentication.',
            ], 403);
        }

        if ($user->two_factor_confirmed_at) {
            return response()->json([
                'status' => false,
                'message' => '2FA is already enabled',
            ], 400);
        }

        $secret = $this->google2fa->generateSecretKey();
        $user->update(['two_factor_secret' => encrypt($secret)]);

        $qrCodeUrl = $this->google2fa->getQRCodeUrl(
            config('app.name'),
            $user->email,
            $secret
        );

        return response()->json([
            'status' => true,
            'secret' => $secret,
            'qr_code_url' => $qrCodeUrl,
        ]);
    }

    public function confirm(Request $request): JsonResponse
    {
        $request->validate(['code' => 'required']);
        $user = auth('api')->user();

        $secret = $this->decryptTwoFactorSecret($user->two_factor_secret);
        if (! $secret) {
            return response()->json(['status' => false, 'message' => 'Please initiate 2FA setup first.'], 400);
        }

        if ($this->google2fa->verifyKey($secret, $request->code)) {
            return DB::transaction(function () use ($user) {
                $plainRecoveryCodes = collect(range(1, 10))->map(fn () => Str::random(10))->toArray();

                $hashedCodes = array_map(fn ($code): string => bcrypt($code), $plainRecoveryCodes);

                $user->update([
                    'two_factor_confirmed_at' => now(),
                    'two_factor_recovery_codes' => encrypt(json_encode($hashedCodes)),
                ]);

                $this->auditService->log($user, '2fa_enabled');

                return response()->json([
                    'status' => true,
                    'message' => '2FA has been successfully enabled.',
                    'recovery_codes' => $plainRecoveryCodes,
                ]);
            });
        }

        return response()->json(['status' => false, 'message' => 'Invalid OTP code from app'], 422);
    }

    public function verifyLogin(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'code' => 'required',
            'challenge_token' => 'required|string',
        ]);

        $user = User::where('email', $request->email)->first();

        if (! $user || ! $user->two_factor_confirmed_at) {
            return response()->json(['status' => false, 'message' => 'Invalid request'], 403);
        }

        if (($statusResponse = $this->sessionService->checkAccountStatus($user)) instanceof JsonResponse) {
            return $statusResponse;
        }

        if (! $this->challengeService->verifyChallenge($request->challenge_token, $user, '2fa')) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid or expired two-factor challenge. Please sign in again.',
            ], 403);
        }

        $attemptKey = "2fa_attempts:{$user->id}:".hash('sha256', (string) $request->challenge_token);

        $inputCode = $request->code;
        $isValid = false;
        $isBackupCode = (strlen($inputCode) !== 6);

        if (! $isBackupCode) {
            $secret = $this->decryptTwoFactorSecret($user->two_factor_secret);
            $isValid = $secret ? $this->google2fa->verifyKey($secret, $inputCode) : false;
        }

        if (! $isValid && $user->two_factor_recovery_codes) {
            $hashedCodes = json_decode(decrypt($user->two_factor_recovery_codes), true);

            foreach ($hashedCodes as $index => $hashedCode) {
                if (Hash::check($inputCode, $hashedCode)) {
                    $isValid = true;

                    unset($hashedCodes[$index]);
                    $user->update([
                        'two_factor_recovery_codes' => encrypt(json_encode(array_values($hashedCodes))),
                    ]);
                    break;
                }
            }

            if ($isBackupCode && ! $isValid) {
                $attempts = $this->otpGuard->incrementCounter($attemptKey, 300);
                if ($attempts >= 5) {
                    $this->challengeService->consumeChallenge($request->challenge_token, '2fa');
                    Cache::forget($attemptKey);

                    return response()->json([
                        'status' => false,
                        'message' => 'Too many invalid verification attempts. Please sign in again.',
                    ], 429);
                }

                return response()->json([
                    'status' => false,
                    'invalid_backup_code' => true,
                    'message' => 'The backup code is invalid or has already been used.',
                ], 401);
            }
        }

        if ($isValid) {
            $this->challengeService->consumeChallenge($request->challenge_token, '2fa');
            Cache::forget($attemptKey);
            $this->auditService->log($user, '2fa_login_verified', ['backup_code' => $isBackupCode], $isBackupCode ? 'warning' : 'info');

            return $this->sessionService->respondWithSession($user, null, [
                'message' => '2FA verified successfully.',
            ]);
        }

        $attempts = $this->otpGuard->incrementCounter($attemptKey, 300);
        if ($attempts >= 5) {
            $this->challengeService->consumeChallenge($request->challenge_token, '2fa');
            Cache::forget($attemptKey);

            return response()->json([
                'status' => false,
                'message' => 'Too many invalid verification attempts. Please sign in again.',
            ], 429);
        }

        return response()->json([
            'status' => false,
            'invalid_verification_code' => true,
            'message' => 'The verification code you entered is incorrect.',
        ], 401);
    }

    public function disable(Request $request): JsonResponse
    {
        $request->validate(['password' => 'required']);
        $user = auth('api')->user();

        if (Hash::check($request->password, $user->password)) {
            $user->update([
                'two_factor_secret' => null,
                'two_factor_confirmed_at' => null,
                'two_factor_recovery_codes' => null,
            ]);

            $this->auditService->log($user, '2fa_disabled', [], 'warning');

            return response()->json(['status' => true, 'message' => '2FA has been disabled.']);
        }

        return response()->json(['status' => false, 'message' => 'Incorrect password'], 403);
    }

    public function regenerateRecoveryCodes(Request $request): JsonResponse
    {
        $request->validate(['password' => 'required']);
        $user = auth('api')->user();

        if (! $user->two_factor_confirmed_at) {
            return response()->json([
                'status' => false,
                'message' => 'Please enable Two-Factor Authentication first.',
            ], 400);
        }

        if (Hash::check($request->password, $user->password)) {
            $plainRecoveryCodes = collect(range(1, 10))->map(fn () => Str::random(10))->toArray();
            $hashedCodes = array_map(fn ($code): string => bcrypt($code), $plainRecoveryCodes);

            $user->update([
                'two_factor_recovery_codes' => encrypt(json_encode($hashedCodes)),
            ]);

            $this->auditService->log($user, '2fa_recovery_codes_regenerated', [], 'warning');

            return response()->json([
                'status' => true,
                'message' => 'New recovery codes generated successfully.',
                'recovery_codes' => $plainRecoveryCodes,
            ]);
        }

        return response()->json(['status' => false, 'message' => 'Incorrect password'], 403);
    }

    public function updateRecoveryEmail(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        $user = auth('api')->user();

        if (! Hash::check($request->password, $user->password)) {
            return response()->json([
                'status' => false,
                'message' => 'Incorrect password. Please try again.',
            ], 403);
        }

        if ($request->email === $user->email) {
            return response()->json([
                'status' => false,
                'message' => 'Recovery email cannot be the same as your primary email address.',
            ], 422);
        }

        $otp = random_int(1000, 9999);

        Otp::updateOrCreate(
            ['user_id' => $user->id, 'type' => OtpType::RECOVERY_EMAIL->value],
            ['otp' => $otp, 'expires_at' => now()->addMinutes(3), 'verified_at' => null],
        );

        $user->update([
            'recovery_email' => $request->email,
            'recovery_email_verified_at' => null,
        ]);

        Notification::route('mail', $request->email)->notify(new RecoveryOtpNotification($otp));

        return response()->json(['status' => true, 'message' => 'OTP sent to recovery email.']);
    }

    public function confirmRecoveryEmail(Request $request): JsonResponse
    {
        $request->validate(['otp' => 'required|digits:4']);
        $user = auth('api')->user();

        $attemptKey = "otp_attempts:recovery_email:{$user->id}";

        $otpRecord = Otp::where('user_id', $user->id)
            ->where('type', OtpType::RECOVERY_EMAIL->value)
            ->first();

        if ($otpRecord && (string) $otpRecord->otp === (string) $request->otp && now()->lt($otpRecord->expires_at)) {
            $user->update([
                'recovery_email_verified_at' => now(),
            ]);

            $otpRecord->delete();
            Cache::forget($attemptKey);

            $this->auditService->log($user, 'recovery_email_verified', ['recovery_email' => $user->recovery_email]);

            return response()->json(['status' => true, 'message' => 'Recovery email verified successfully.']);
        }

        if ($otpRecord) {
            $attempts = $this->otpGuard->incrementCounter($attemptKey, 300);
            if ($attempts >= 5) {
                $otpRecord->delete();
                Cache::forget($attemptKey);

                return response()->json([
                    'status' => false,
                    'message' => 'Too many invalid OTP attempts. Please request a new code.',
                ], 429);
            }
        }

        return response()->json(['status' => false, 'message' => 'Invalid or expired OTP.'], 422);
    }

    public function resendRecoveryEmailOtp(Request $request): JsonResponse
    {
        $user = auth('api')->user();

        if (! $user->recovery_email) {
            return response()->json([
                'status' => false,
                'message' => 'No recovery email found. Please add a recovery email first.',
            ], 422);
        }

        if ($user->recovery_email_verified_at) {
            return response()->json([
                'status' => false,
                'message' => 'Recovery email is already verified.',
            ], 400);
        }

        if ($request->filled('email') && $request->email !== $user->recovery_email) {
            return response()->json([
                'status' => false,
                'message' => 'The provided email does not match your pending recovery email.',
            ], 422);
        }

        $otpRecord = Otp::where('user_id', $user->id)
            ->where('type', OtpType::RECOVERY_EMAIL->value)
            ->first();

        if ($otpRecord?->expires_at && now()->lt($otpRecord->expires_at)) {
            $remainingSeconds = (int) ceil(now()->diffInSeconds($otpRecord->expires_at, false));

            if ($remainingSeconds > 0) {
                $formattedTime = sprintf('%02d:%02d min', floor($remainingSeconds / 60), $remainingSeconds % 60);

                return response()->json([
                    'status' => false,
                    'message' => "Please wait {$formattedTime} before requesting a new code.",
                ], 429);
            }
        }

        $otp = random_int(1000, 9999);

        Otp::updateOrCreate(
            ['user_id' => $user->id, 'type' => OtpType::RECOVERY_EMAIL->value],
            ['otp' => $otp, 'expires_at' => now()->addMinutes(3), 'verified_at' => null],
        );

        Notification::route('mail', $user->recovery_email)->notify(new RecoveryOtpNotification($otp));

        return response()->json([
            'status' => true,
            'message' => 'OTP sent to recovery email.',
        ]);
    }

    public function recoveryInit(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'challenge_token' => 'required|string',
        ]);

        $user = $this->resolveRecoveryUser($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        if (! $user->recovery_email || ! $user->recovery_email_verified_at) {
            return response()->json(['status' => false, 'message' => 'No recovery options found for this account.'], 404);
        }

        // Email recovery takes longer than typing a TOTP code; keep the sign-in challenge alive for it.
        $this->challengeService->extendChallenge($request->challenge_token, $user, '2fa', 15);

        $parts = explode('@', $user->recovery_email);
        $localPart = $parts[0] ?? '';
        $domainPart = $parts[1] ?? '';
        $maskedLocal = strlen($localPart) > 4
            ? substr($localPart, 0, 3).'****'.substr($localPart, -2)
            : substr($localPart, 0, 1).'****';
        $maskedEmail = $maskedLocal.'@'.$domainPart;

        return response()->json([
            'status' => true,
            'masked_email' => $maskedEmail,
            'message' => 'Please enter your full recovery email to receive the code.',
        ]);
    }

    public function recoverySendOtp(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'recovery_email' => 'required|email',
            'challenge_token' => 'required|string',
        ]);

        $user = $this->resolveRecoveryUser($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        if (
            ! $user->recovery_email ||
            $user->recovery_email !== $request->recovery_email ||
            ! $user->recovery_email_verified_at
        ) {
            return response()->json([
                'status' => false,
                'message' => 'The recovery email address is incorrect or not verified.',
            ], 422);
        }

        $otp = random_int(1000, 9999);
        Otp::updateOrCreate(
            ['user_id' => $user->id, 'type' => OtpType::RECOVERY->value],
            ['otp' => $otp, 'expires_at' => now()->addMinutes(10), 'verified_at' => null],
        );

        $this->challengeService->extendChallenge($request->challenge_token, $user, '2fa', 15);

        Notification::route('mail', $user->recovery_email)->notify(new RecoveryOtpNotification($otp));

        return response()->json([
            'status' => true,
            'message' => 'Verification code sent to your recovery email.',
        ]);
    }

    public function recoveryVerify(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'otp' => 'required|digits:4',
            'challenge_token' => 'required|string',
        ]);

        $user = $this->resolveRecoveryUser($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        if ($this->otpGuard->isLocked('2fa_recovery', $user->email)) {
            return response()->json([
                'status' => false,
                'message' => $this->otpGuard->lockedMessage(),
            ], 429);
        }

        $otpRecord = Otp::where('user_id', $user->id)->where('type', OtpType::RECOVERY->value)->first();
        $attemptKey = "otp_attempts:recovery:{$user->id}";

        if ($otpRecord && (string) $otpRecord->otp === (string) $request->otp && now()->lt($otpRecord->expires_at)) {
            $otpRecord->delete();
            Cache::forget($attemptKey);
            $this->otpGuard->clear('2fa_recovery', $user->email);
            $this->challengeService->consumeChallenge($request->challenge_token, '2fa');

            $this->auditService->log($user, '2fa_recovery_login', [], 'warning');

            return $this->sessionService->respondWithSession($user, null, [
                'message' => 'Recovery code verified successfully.',
            ]);
        }

        if ($otpRecord) {
            $this->otpGuard->recordFailure('2fa_recovery', $user->email);
            $attempts = $this->otpGuard->incrementCounter($attemptKey, 600);
            if ($attempts >= 5) {
                $otpRecord->delete();
                Cache::forget($attemptKey);

                return response()->json([
                    'status' => false,
                    'message' => 'Too many invalid OTP attempts. Please request a new code.',
                ], 429);
            }
        }

        return response()->json(['status' => false, 'message' => 'Invalid or expired OTP.'], 422);
    }

    protected function respondWithToken(string $token, User $user): JsonResponse
    {
        $roleName = $user->getRoleNames()->first();
        $user->makeHidden('roles');
        $user->role = $roleName;

        return response()->json([
            'success' => true,
            'is_onboarding' => $user->profile()->exists(),
            'user' => $user,
            'token' => $token,
            'token_type' => 'bearer',
            'expires_in' => auth('api')->factory()->getTTL() * 60,
        ]);
    }

    public function recoveryResendOtp(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'challenge_token' => 'required|string',
        ]);

        $user = $this->resolveRecoveryUser($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        if (! $user->recovery_email || ! $user->recovery_email_verified_at) {
            return response()->json(['status' => false, 'message' => 'No verified recovery email found.'], 422);
        }

        $otpRecord = Otp::where('user_id', $user->id)
            ->where('type', OtpType::RECOVERY->value)
            ->first();

        if ($otpRecord?->expires_at && now()->lt($otpRecord->expires_at)) {
            $currentRemainingSeconds = now()->diffInSeconds($otpRecord->expires_at, false);
            $waitAttempt = (int) ceil($currentRemainingSeconds - 540);

            if ($waitAttempt > 0) {
                $formattedTime = sprintf('%02d:%02d min', floor($waitAttempt / 60), $waitAttempt % 60);

                return response()->json([
                    'status' => false,
                    'message' => "Please wait {$formattedTime} before requesting a new code.",
                ], 429);
            }
        }

        $otp = random_int(1000, 9999);
        Otp::updateOrCreate(
            ['user_id' => $user->id, 'type' => OtpType::RECOVERY->value],
            ['otp' => $otp, 'expires_at' => now()->addMinutes(10), 'verified_at' => null],
        );

        $this->challengeService->extendChallenge($request->challenge_token, $user, '2fa', 15);

        Notification::route('mail', $user->recovery_email)->notify(new RecoveryOtpNotification($otp));

        return response()->json(['status' => true, 'message' => 'A new verification code has been sent.']);
    }

    /**
     * Every 2FA recovery step must carry the challenge token that /login or /admin/login issued
     * after the password check, so knowing only the primary email is never enough.
     * The challenge is bound to the user and only issued by the matching portal, which keeps
     * admin and member sign-in isolated just like verifyLogin.
     */
    private function resolveRecoveryUser(Request $request): User|JsonResponse
    {
        $user = User::where('email', $request->email)->first();

        if (
            ! $user ||
            ! $user->two_factor_confirmed_at ||
            ! $this->challengeService->verifyChallenge((string) $request->challenge_token, $user, '2fa')
        ) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid or expired two-factor challenge. Please sign in again.',
            ], 403);
        }

        if (($statusResponse = $this->sessionService->checkAccountStatus($user)) instanceof JsonResponse) {
            return $statusResponse;
        }

        return $user;
    }

    /**
     * Decrypt a stored 2FA secret, supporting legacy unencrypted secrets.
     */
    private function decryptTwoFactorSecret(?string $storedSecret): ?string
    {
        if (! $storedSecret) {
            return null;
        }

        try {
            return (string) decrypt($storedSecret);
        } catch (\Throwable) {
            return $storedSecret;
        }
    }
}
