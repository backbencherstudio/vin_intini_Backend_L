<?php

namespace App\Http\Controllers\Api;

use App\Enums\OtpType;
use App\Http\Controllers\Controller;
use App\Models\FcmToken;
use App\Models\Industry;
use App\Models\LoginActivity;
use App\Models\Otp;
use App\Models\Skill;
use App\Models\User;
use App\Notifications\RegisterOtpNotification;
use App\Services\Auth\ChallengeService;
use App\Services\Auth\OtpAttemptGuard;
use App\Services\Auth\RefreshTokenService;
use App\Services\Auth\SessionIssuanceService;
use App\Services\Profile\ProfileSetupChecklistService;
use App\Services\Security\SecurityAuditService;
use Illuminate\Auth\Events\Login;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;
use Tymon\JWTAuth\Exceptions\TokenBlacklistedException;

class AuthController extends Controller
{
    public function __construct(
        protected SessionIssuanceService $sessionService,
        protected ChallengeService $challengeService,
        protected RefreshTokenService $refreshTokenService,
        protected SecurityAuditService $auditService,
        protected ProfileSetupChecklistService $setupChecklistService,
        protected OtpAttemptGuard $otpGuard,
    ) {}

    public function login(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'password' => 'required|string|min:6',
            'fcm_token' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $credentials = $validator->validated();

        $user = User::withTrashed()->where('email', $credentials['email'])->first();
        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid credentials',
            ], 401);
        }

        // Strict isolation: Administrative accounts are strictly blocked from user portal sign-in
        if ($user->hasRole('admin')) {
            return response()->json([
                'success' => false,
                'message' => 'Administrative accounts are not permitted to log in via the user portal. Please sign in through the Admin Portal.',
            ], 403);
        }

        if (($statusResponse = $this->sessionService->checkAccountStatus($user)) instanceof JsonResponse) {
            return $statusResponse;
        }

        // Save the FCM token before the 2FA check so it persists even when
        // authentication pauses for the two-factor code.
        if (! empty($credentials['fcm_token'])) {
            FcmToken::assignTo($user, $credentials['fcm_token']);
        }

        // Check if 2FA is enabled and confirmed
        if ($user->two_factor_confirmed_at) {
            $challengeToken = $this->challengeService->createChallenge($user, '2fa', 5);

            return response()->json([
                'status' => '2fa_required',
                'two_factor_enabled' => true,
                'email' => $user->email,
                'challenge_token' => $challengeToken,
                'message' => 'Two-factor authentication is required. Please provide your code.',
            ], 200);
        }

        if ($user->hasRole('user') && ! $user->is_verified) {
            $otpRecord = Otp::where('user_id', $user->id)
                ->where('type', OtpType::REGISTRATION->value)
                ->first();

            $sendNewOtp = false;
            if (! $otpRecord || ! $otpRecord->expires_at || now()->gte($otpRecord->expires_at)) {
                $sendNewOtp = true;
            }

            if ($sendNewOtp) {
                try {
                    $otp = random_int(1000, 9999);
                    Otp::updateOrCreate(
                        ['user_id' => $user->id, 'type' => OtpType::REGISTRATION->value],
                        ['otp' => $otp, 'expires_at' => now()->addMinutes(3), 'verified_at' => null],
                    );
                    $user->notify(new RegisterOtpNotification($otp));
                } catch (\Exception) {
                    // Silently fail to avoid breaking auth flow if mail driver is down
                }
            }

            return response()->json([
                'success' => false,
                'status' => 'unverified_email',
                'email' => $user->email,
                'message' => 'Please verify your email with OTP before login.',
            ], 403);
        }

        // Attempt login (JWT token) — only pass actual auth columns,
        // fcm_token/device fields are handled separately below.
        /** @var string|false $token */
        $token = auth('api')->attempt([
            'email' => $credentials['email'],
            'password' => $credentials['password'],
        ]);

        if (! $token) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid credentials',
            ], 401);
        }

        $user = auth('api')->user();

        return $this->sessionService->respondWithSession($user, $token);
    }

    /**
     * Dedicated admin authentication with strict RBAC gating.
     */
    public function adminLogin(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'password' => 'required|string',
            'fcm_token' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        $credentials = $validator->validated();

        $user = User::withTrashed()->where('email', $credentials['email'])->first();
        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid credentials',
            ], 401);
        }

        // Strict RBAC gate: Only users with the admin role can log into the admin portal
        if (! $user->hasRole('admin')) {
            return response()->json([
                'success' => false,
                'message' => 'Access denied. You do not have administrative privileges.',
            ], 403);
        }

        if (($statusResponse = $this->sessionService->checkAccountStatus($user)) instanceof JsonResponse) {
            return $statusResponse;
        }

        if (! empty($credentials['fcm_token'])) {
            FcmToken::assignTo($user, $credentials['fcm_token']);
        }

        // Check if 2FA is enabled and confirmed
        if ($user->two_factor_confirmed_at) {
            $challengeToken = $this->challengeService->createChallenge($user, '2fa', 5);

            return response()->json([
                'status' => '2fa_required',
                'two_factor_enabled' => true,
                'email' => $user->email,
                'challenge_token' => $challengeToken,
                'message' => 'Two-factor authentication is required. Please provide your code.',
            ], 200);
        }

        /** @var string|false $token */
        $token = auth('api')->attempt([
            'email' => $credentials['email'],
            'password' => $credentials['password'],
        ]);

        if (! $token) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid credentials',
            ], 401);
        }

        $user = auth('api')->user();

        return $this->sessionService->respondWithSession($user, $token);
    }

    public function me()
    {
        $user = auth('api')->user();

        if (! $user) {
            return response()->json(['status' => 'error', 'message' => 'Unauthorized'], 401);
        }

        $industry = Industry::where('created_by', $user->id)
            ->withCount('followers')
            ->first();

        $user->load(['roles', 'profile.currentPosition', 'educations.institution']);

        $user->educations->sortByDesc('id')->first();

        $subscription = $user->activeSubscription()
            ?? $user->subscriptions()->with('plan')->latest()->first();
        $isSubscribed = (bool) $subscription?->grantsAccess();

        return response()->json([
            'success' => true,
            'is_onboarding' => (bool) $user->profile,
            // Lets a member whose plan ended still find their publications to delete them.
            'my_publications_count' => $user->publications()->whereNull('industry_id')->count(),
            'setup_checklist' => $this->setupChecklistService->resolveForUser($user),
            'user' => [
                'id' => $user->id,
                'username' => $user->username,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'title' => $user->title,
                'email' => $user->email,
                'mobile' => $user->mobile,
                'profile_image_url' => $user->profile_image_url,
                'has_verified_badge' => (bool) $user?->has_verified_badge,
                'cover_image_url' => $user->cover_image_url,
                'role' => $user->roles->pluck('name')->implode(', '),
                'member_since' => $user->created_at->toDateString(),

                'two_factor_enabled' => (bool) $user->two_factor_confirmed_at,
                'recovery_email' => $user->recovery_email,
                'recovery_email_verified' => (bool) $user->recovery_email_verified_at,
                'educations_count' => $user->educations->count(),

                'profile' => $user->profile ? [
                    'privacy_profile_activity' => $user->profile->privacy_profile_activity,
                    'privacy_profile_visibility' => $user->profile->privacy_profile_visibility,
                    'profile_viewing_mode' => $user->profile->profile_viewing_mode ?? 'full',
                    'address' => $user->profile->address,
                    'country' => $user->profile->country,

                    'state' => $user->profile->state ? [
                        'id' => $user->profile->state->id,
                        'name' => $user->profile->state->name,
                    ] : null,

                    'postal_code' => $user->profile->postal_code,
                    'profession' => $user->profile->profession,

                    'interests' => $user->profile->interests,
                    'notify_jobs' => (bool) ($user->profile->notify_jobs ?? true),
                    'notify_publications' => (bool) ($user->profile->notify_publications ?? true),
                    'notify_residency' => (bool) ($user->profile->notify_residency ?? true),
                    'notify_offers' => (bool) ($user->profile->notify_offers ?? true),

                    'skills' => Skill::query()
                        ->whereIn('id', $user->profile->skills_id ?? [])
                        ->orderBy('name')
                        ->pluck('name')
                        ->values(),

                    'current_position' => $user->profile->currentPosition ? [
                        'id' => $user->profile->currentPosition->id,
                        'company_name' => $user->profile->currentPosition->name,
                    ] : null,

                    'institution' => $user->profile->currentInstitute ? [
                        'id' => $user->profile->currentInstitute->id,
                        'name' => $user->profile->currentInstitute->name,
                    ] : null,

                    'about' => $user->profile->about,
                ] : null,
            ],
            'subscription' => [
                'is_subscribed' => $isSubscribed,
                'plan_id' => $isSubscribed ? $subscription->plan_id : null,
                'plan_name' => $isSubscribed ? $subscription->plan?->name : null,
                'plan_type' => $isSubscribed ? $subscription->plan?->plan_type : null,
                'status' => $isSubscribed ? $subscription->status : null,
                'features' => $isSubscribed ? ($subscription->plan?->features ?? []) : [],
                'expires_at' => $isSubscribed ? $subscription->current_period_end?->toIso8601String() : null,
                'will_renew' => $isSubscribed ? (! $subscription->cancel_at_period_end && ! $subscription->isComplimentary()) : null,
                'is_complimentary' => $isSubscribed && $subscription->isComplimentary(),
                // Set while a failed renewal is retried: access ends then unless the card is fixed.
                'access_until' => $isSubscribed ? $subscription->graceEndsAt()?->toIso8601String() : null,
            ],
            'industry' => [
                'can_create_company_page' => $user->canCreateCompanyPage(),
                'has_company' => (bool) $industry,
                'total_followers' => (int) ($industry?->followers_count ?? 0),
                'company' => $industry ? [
                    'id' => $industry->id,
                    'name' => $industry->name,
                    'slug' => $industry->slug,
                    'industry' => $industry->industry,
                    'website' => $industry->website,
                    'address' => $industry->address,
                    'company_size' => $industry->company_size,
                    'tagline' => $industry->tagline,
                    'description' => $industry->description,
                    'logo' => $industry->logo,
                    'has_verified_badge' => (bool) $industry?->has_verified_badge,
                    'cover_image' => $industry->cover_image,
                    'followers_count' => (int) $industry->followers_count,
                ] : null,
            ],
        ]);
    }

    public function logout()
    {
        try {
            $user = auth('api')->user();

            if (! $user) {
                return response()->json(['success' => false, 'message' => 'User not found'], 401);
            }

            if ($fcmToken = request('fcm_token')) {
                $user->fcmTokens()->where('fcm_token', $fcmToken)->delete();
            }

            $payload = auth('api')->payload();
            if ($payload) {
                $tokenId = $payload->get('jti');
                $activity = LoginActivity::where('token_id', $tokenId)
                    ->where('user_id', $user->id)
                    ->first();

                if ($activity) {
                    $activity->update(['is_active' => 0]);
                    $this->refreshTokenService->revokeForActivities([$activity->id]);
                }

                if (is_string($tokenId) && $tokenId !== '') {
                    Cache::put(
                        "revoked_jti:{$tokenId}",
                        true,
                        now()->addMinutes((int) config('jwt.rolling_window', 43200)),
                    );
                }
            }

            $this->refreshTokenService->revokeByPlainToken(
                request()->cookie(RefreshTokenService::REFRESH_COOKIE_NAME) ?: request()->input('refresh_token')
            );

            $this->auditService->log($user, 'logout');

            auth('api')->logout();

            $response = response()->json([
                'success' => true,
                'message' => 'Successfully logged out',
            ]);

            return $this->refreshTokenService->clearRefreshCookie($response, request());
        } catch (\Exception) {
            $response = response()->json([
                'success' => true,
                'message' => 'Successfully logged out',
            ]);

            return $this->refreshTokenService->clearRefreshCookie($response, request());
        }
    }

    public function refresh(Request $request)
    {
        $opaqueRefresh = $request->cookie(RefreshTokenService::REFRESH_COOKIE_NAME)
            ?: $request->input('refresh_token');

        if (is_string($opaqueRefresh) && trim($opaqueRefresh) !== '') {
            $rotated = $this->refreshTokenService->rotate($opaqueRefresh, $request);

            if ($rotated['status'] === 'reused') {
                $resp = response()->json([
                    'success' => false,
                    'message' => 'Your session has expired or is no longer valid. Please sign in again.',
                ], 401);

                return $this->refreshTokenService->clearRefreshCookie($resp, $request);
            }

            if ($rotated['status'] !== 'ok') {
                $resp = response()->json([
                    'success' => false,
                    'message' => 'Session is inactive or expired. Please login again.',
                ], 401);

                return $this->refreshTokenService->clearRefreshCookie($resp, $request);
            }

            $response = $this->respondWithToken($rotated['jwt'], $rotated['user']);

            return $this->refreshTokenService->attachRefreshCookie($response, $rotated['plain'], $request);
        }

        $token = auth('api')->getToken();

        if (! $token) {
            return response()->json(['success' => false, 'message' => 'Token not provided'], 401);
        }

        try {
            $oldJti = $this->getJtiFromToken($token);

            $loginActivity = LoginActivity::where('token_id', $oldJti)->first();

            if (! $loginActivity || ! $loginActivity->is_active) {
                return response()->json(['success' => false, 'message' => 'Session is inactive. Please login again.'], 401);
            }

            $rollingMinutes = config('jwt.rolling_window');

            if ($loginActivity->updated_at->lt(now()->subMinutes($rollingMinutes))) {
                $loginActivity->update(['is_active' => false]);

                return response()->json(['success' => false, 'message' => 'Session expired. Please login again.'], 401);
            }

            $newToken = auth('api')->refresh();
            $user = auth('api')->setToken($newToken)->user();

            if (! $user) {
                return response()->json(['success' => false, 'message' => 'User not found'], 401);
            }

            $newJti = auth('api')->setToken($newToken)->getPayload()->get('jti');

            $loginActivity->update([
                'token_id' => $newJti,
                'updated_at' => now(),
                'is_active' => true,
            ]);

            $issued = $this->refreshTokenService->issue($user, $loginActivity, is_string($newJti) ? $newJti : null, $request);
            $response = $this->respondWithToken($newToken, $user);

            return $this->refreshTokenService->attachRefreshCookie($response, $issued['plain'], $request);
        } catch (TokenBlacklistedException) {
            return response()->json(['success' => false, 'message' => 'Session blacklisted. Please login again.'], 401);
        } catch (\Exception) {
            return response()->json(['success' => false, 'message' => 'Invalid token or session error'], 401);
        }
    }

    private function getJtiFromToken(?string $token): ?string
    {
        if (! $token) {
            return null;
        }

        try {
            $parts = explode('.', $token);
            if (count($parts) !== 3) {
                return null;
            }
            $payload = json_decode(base64_decode($parts[1]), true);

            return $payload['jti'] ?? null;
        } catch (\Exception) {
            return null;
        }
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

    public function register(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email' => 'required|email',
            'password' => ['required', 'string', Password::min(8)->letters()->numbers()],
            'terms' => 'required|accepted',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $email = strtolower(trim((string) $request->email));

        // Include soft-deleted accounts: the email stays unique while an account awaits purge,
        // so creating a new user for it would fail on the unique index.
        $existingUser = User::withTrashed()->where('email', $email)->first();
        if ($existingUser?->trashed()) {
            return $this->pendingDeletionRegisterResponse();
        }

        if ($existingUser && $existingUser->is_verified) {
            return response()->json([
                'status' => false,
                'message' => 'This email is already registered.',
            ], 409);
        }

        try {
            $otp = random_int(1000, 9999);
            $role = Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);

            $result = DB::transaction(function () use ($email, $request, $otp, $role) {
                $user = User::withTrashed()->where('email', $email)->lockForUpdate()->first();

                if ($user) {
                    if ($user->trashed()) {
                        return [
                            'code' => 409,
                            'payload' => $this->pendingDeletionRegisterResponse()->getData(true),
                        ];
                    }

                    if ($user->is_verified) {
                        return [
                            'code' => 409,
                            'payload' => [
                                'status' => false,
                                'message' => 'This email is already registered.',
                            ],
                        ];
                    }

                    $user->update([
                        'password' => Hash::make($request->password),
                        'is_verified' => false,
                        'terms_accepted_at' => now(),
                    ]);

                    Otp::updateOrCreate(
                        ['user_id' => $user->id, 'type' => OtpType::REGISTRATION->value],
                        [
                            'otp' => $otp,
                            'expires_at' => now()->addMinutes(3),
                            'verified_at' => null,
                        ],
                    );

                    if (! $user->hasRole('user')) {
                        $user->assignRole($role);
                    }

                    $user->notify(new RegisterOtpNotification($otp));

                    return [
                        'code' => 200,
                        'payload' => [
                            'status' => true,
                            'message' => 'OTP resent to your email.',
                        ],
                    ];
                }

                $user = User::create([
                    'email' => $email,
                    'password' => Hash::make($request->password),
                    'is_verified' => false,
                    'terms_accepted_at' => now(),
                ]);

                Otp::updateOrCreate(
                    ['user_id' => $user->id, 'type' => OtpType::REGISTRATION->value],
                    [
                        'otp' => $otp,
                        'expires_at' => now()->addMinutes(3),
                        'verified_at' => null,
                    ],
                );

                $user->assignRole($role);

                $user->notify(new RegisterOtpNotification($otp));

                return [
                    'code' => 201,
                    'payload' => [
                        'status' => true,
                        'message' => 'Registration successful. OTP sent to your email.',
                    ],
                ];
            }, 3);

            return response()->json($result['payload'], $result['code']);
        } catch (\Throwable $e) {
            Log::error('Registration failed: '.$e->getMessage(), [
                'exception' => $e,
                'email' => $email,
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Registration failed.',
            ], 500);
        }
    }

    public function verifyRegisterOtp(Request $request)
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

        $email = strtolower(trim((string) $request->email));
        $user = User::where('email', $email)->first();

        if (! $user) {
            return response()->json([
                'status' => false,
                'message' => 'User not found',
            ], 404);
        }

        if (($statusResponse = $this->sessionService->checkAccountStatus($user)) instanceof JsonResponse) {
            return $statusResponse;
        }

        if ($user->is_verified) {
            return response()->json([
                'status' => false,
                'message' => 'Email is already verified. Please sign in.',
            ], 400);
        }

        $otpRecord = Otp::where('user_id', $user->id)
            ->where('type', OtpType::REGISTRATION->value)
            ->first();

        $attemptKey = "otp_attempts:register:{$user->id}";

        if ($this->otpGuard->isLocked('register', $user->email)) {
            return response()->json([
                'status' => false,
                'message' => $this->otpGuard->lockedMessage(),
            ], 429);
        }

        if (! $otpRecord || (string) $otpRecord->otp !== (string) $request->otp) {
            if ($otpRecord) {
                $this->otpGuard->recordFailure('register', $user->email);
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

        if (! $otpRecord->expires_at || now()->gt($otpRecord->expires_at)) {
            return response()->json([
                'status' => false,
                'message' => 'OTP expired',
                'can_resend_otp' => true,
            ], 400);
        }

        Cache::forget($attemptKey);
        $this->otpGuard->clear('register', $user->email);

        return DB::transaction(function () use ($user, $otpRecord) {
            $user->forceFill([
                'is_verified' => true,
            ])->save();

            $otpRecord->delete();

            if ($user->is_suspended) {
                return response()->json([
                    'status' => false,
                    'message' => 'Your account has been suspended. Please contact support.',
                ], 403);
            }

            return $this->sessionService->respondWithSession($user, null, [
                'message' => 'Email verified successfully.',
                'token_type' => 'bearer',
                'expires_in' => auth('api')->factory()->getTTL() * 60,
            ]);
        });
    }

    public function resendRegisterOtp(Request $request)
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

        $email = strtolower(trim((string) $request->email));
        $user = User::where('email', $email)->first();
        if (! $user) {
            return response()->json([
                'status' => false,
                'message' => 'User not found',
            ], 404);
        }

        if ($user->is_verified) {
            return response()->json([
                'status' => true,
                'message' => 'Email already verified.',
            ], 200);
        }

        $otpRecord = Otp::where('user_id', $user->id)
            ->where('type', OtpType::REGISTRATION->value)
            ->first();

        // 60-second cooldown between resend requests (not the full 3 minute validity!)
        if ($otpRecord?->updated_at && $otpRecord->updated_at->gt(now()->subSeconds(60))) {
            $remainingSeconds = 60 - (int) now()->diffInSeconds($otpRecord->updated_at);
            if ($remainingSeconds > 0) {
                return response()->json([
                    'status' => false,
                    'message' => "Please wait {$remainingSeconds} seconds before requesting a new OTP.",
                ], 429);
            }
        }

        try {
            $otp = random_int(1000, 9999);

            Otp::updateOrCreate(
                ['user_id' => $user->id, 'type' => OtpType::REGISTRATION->value],
                [
                    'otp' => $otp,
                    'expires_at' => now()->addMinutes(3),
                    'verified_at' => null,
                ],
            );

            $user->notify(new RegisterOtpNotification($otp));

            return response()->json([
                'status' => true,
                'message' => 'OTP resent to your email.',
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Resend OTP failed: '.$e->getMessage(), [
                'exception' => $e,
                'email' => $email,
            ]);

            return response()->json([
                'status' => false,
                'message' => 'Failed to resend OTP.',
            ], 500);
        }
    }

    private function pendingDeletionRegisterResponse(): JsonResponse
    {
        return response()->json([
            'status' => 'pending_deletion',
            'message' => 'An account with this email is scheduled for deletion. Sign in with your existing password to restore it, or wait until the deletion is complete to register again.',
        ], 409);
    }
}
