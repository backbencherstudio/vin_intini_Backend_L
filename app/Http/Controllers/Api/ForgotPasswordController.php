<?php

namespace App\Http\Controllers\Api;

use App\Enums\OtpType;
use App\Http\Controllers\Controller;
use App\Models\DeletedAccountLog;
use App\Models\LoginActivity;
use App\Models\Otp;
use App\Models\User;
use App\Notifications\PasswordOtpNotification;
use App\Services\Auth\OtpAttemptGuard;
use App\Services\Auth\RefreshTokenService;
use App\Services\Security\SecurityAuditService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

class ForgotPasswordController extends Controller
{
    public function __construct(
        protected OtpAttemptGuard $otpGuard,
    ) {}

    public function sendOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email|exists:users,email',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = User::withTrashed()->where('email', $request->email)->first();

        $otp = random_int(1000, 9999);

        Otp::updateOrCreate(
            ['user_id' => $user->id, 'type' => OtpType::PASSWORD_RESET->value],
            [
                'otp' => $otp,
                'expires_at' => Carbon::now()->addMinutes(3),
                'verified_at' => null,
            ]
        );

        // Queue notification
        $user->notify(new PasswordOtpNotification($otp));

        return response()->json([
            'status' => true,
            'message' => 'OTP sent to your email',
        ]);
    }

    public function verifyOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email|exists:users,email',
            'otp' => 'required|string|digits:4',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = User::withTrashed()->where('email', $request->email)->first();

        $otpRecord = Otp::where('user_id', $user->id)
            ->where('type', OtpType::PASSWORD_RESET->value)
            ->first();

        $attemptKey = "otp_attempts:password_reset:{$user->id}";

        if ($this->otpGuard->isLocked('password_reset', $user->email)) {
            return response()->json([
                'status' => false,
                'message' => $this->otpGuard->lockedMessage(),
            ], 429);
        }

        if (! $otpRecord || (string) $otpRecord->otp !== (string) $request->otp) {
            if ($otpRecord) {
                $this->otpGuard->recordFailure('password_reset', $user->email);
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

            return response()->json([
                'status' => false,
                'message' => 'Invalid OTP',
            ], 400);
        }

        if (Carbon::now()->gt(Carbon::parse($otpRecord->expires_at))) {
            return response()->json([
                'status' => false,
                'message' => 'OTP expired',
            ], 400);
        }

        Cache::forget($attemptKey);
        $this->otpGuard->clear('password_reset', $user->email);

        $resetToken = Str::random(64);

        return DB::transaction(function () use ($user, $otpRecord, $resetToken) {
            $otpRecord->delete();

            DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => $user->email],
                [
                    'token' => Hash::make($resetToken),
                    'created_at' => Carbon::now(),
                    'expires_at' => Carbon::now()->addMinutes(15),
                ]
            );

            return response()->json([
                'status' => true,
                'message' => 'OTP verified successfully',
                'reset_token' => $resetToken,
            ]);
        });
    }

    public function resetPassword(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email|exists:users,email',
            'new_password' => ['required', 'string', 'confirmed', Password::min(8)->letters()->numbers()],
            // Only the reset_token issued by /verify-otp is accepted: a direct-OTP branch here had
            // no attempt counter and allowed brute forcing the 4-digit code.
            'reset_token' => 'required|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = User::withTrashed()->where('email', $request->email)->first();

        $record = DB::table('password_reset_tokens')->where('email', $request->email)->first();

        if (! $record || ! Hash::check($request->reset_token, $record->token)) {
            return response()->json([
                'status' => false,
                'message' => 'Invalid or expired password reset token.',
            ], 400);
        }

        // Links an admin sends carry their own expiry; codes a member types last 15 minutes.
        $expiresAt = ! empty($record->expires_at)
            ? Carbon::parse($record->expires_at)
            : Carbon::parse($record->created_at)->addMinutes(15);

        if ($expiresAt->isPast()) {
            DB::table('password_reset_tokens')->where('email', $request->email)->delete();

            return response()->json([
                'status' => false,
                'message' => 'Password reset token has expired.',
            ], 400);
        }

        return DB::transaction(function () use ($user, $request) {
            // Atomically consume token and OTP
            DB::table('password_reset_tokens')->where('email', $request->email)->delete();
            Otp::where('user_id', $user->id)->where('type', OtpType::PASSWORD_RESET->value)->delete();

            if ($user->trashed()) {
                $user->restore();
                DeletedAccountLog::where('user_id', $user->id)->delete();
            }

            $user->password = Hash::make($request->new_password);
            $user->has_password = true;
            $user->save();

            // === previous active sessions inactivity & token revocation ===
            $activeQuery = LoginActivity::where('user_id', $user->id)->where('is_active', true);
            $tokenIds = (clone $activeQuery)->pluck('token_id')->all();
            $activeQuery->update(['is_active' => false]);

            $ttl = now()->addMinutes((int) (config('jwt.rolling_window') ?? 43200));
            foreach ($tokenIds as $tid) {
                if (is_string($tid) && $tid !== '') {
                    Cache::put("revoked_jti:{$tid}", true, $ttl);
                }
            }

            app(RefreshTokenService::class)->revokeAllForUser($user->id);
            app(SecurityAuditService::class)->log($user, 'password_reset', [], 'warning', $request);
            // ===========================================

            return response()->json([
                'status' => true,
                'message' => 'Password reset successfully',
            ]);
        });
    }
}
