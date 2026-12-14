<?php

declare(strict_types=1);

namespace App\Providers;

use App\Services\Billing\RevenueCatService;
use App\Services\Settings\IntegrationSettingsService;
use App\Services\Social\VerifiedBadges;
use App\Services\Socialite\AppleProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\DevCommands;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use SocialiteProviders\Manager\SocialiteWasCalled;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(RevenueCatService::class);
        // Per-request memo of who shows the verified badge; Octane resets scoped bindings.
        $this->app->scoped(VerifiedBadges::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(IntegrationSettingsService $settings): void
    {
        DevCommands::artisan('serve', 'server');
        DevCommands::artisan('schedule:work', 'schedule');
        $settings->applyOverrides(! $this->app->environment('testing'));

        // A queue worker boots once too: if the database was down then, load the keys before the next job.
        Queue::before(fn () => $this->app->make(IntegrationSettingsService::class)
            ->refreshIfStale(! $this->app->environment('testing')));

        Event::listen(SocialiteWasCalled::class, fn (SocialiteWasCalled $event) => $event->extendSocialite('apple', AppleProvider::class));

        // High-concurrency Rate Limiters (Per-IP bursting with strict per-email abuse prevention)
        RateLimiter::for('api-register', function (Request $request) {
            $email = strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinute(60)->by($request->ip())->response(function () {
                    return response()->json([
                        'status' => false,
                        'message' => 'Too many registration requests from this network. Please wait a minute and try again.',
                    ], 429);
                }),
                Limit::perMinute(5)->by($email ?: $request->ip())->response(function () {
                    return response()->json([
                        'status' => false,
                        'message' => 'Too many registration attempts for this email. Please wait a minute and try again.',
                    ], 429);
                }),
            ];
        });

        RateLimiter::for('api-resend-otp', function (Request $request) {
            $email = strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinute(30)->by($request->ip())->response(function () {
                    return response()->json([
                        'status' => false,
                        'message' => 'Too many OTP requests from this network. Please wait a minute and try again.',
                    ], 429);
                }),
                Limit::perMinute(3)->by($email ?: $request->ip())->response(function () {
                    return response()->json([
                        'status' => false,
                        'message' => 'Too many OTP resend attempts. Please wait a minute before requesting another code.',
                    ], 429);
                }),
            ];
        });

        RateLimiter::for('api-verify-otp', function (Request $request) {
            $email = strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinute(60)->by($request->ip())->response(function () {
                    return response()->json([
                        'status' => false,
                        'message' => 'Too many verification requests from this network. Please wait a moment and try again.',
                    ], 429);
                }),
                Limit::perMinute(10)->by($email ?: $request->ip())->response(function () {
                    return response()->json([
                        'status' => false,
                        'message' => 'Too many invalid attempts. Please wait a moment and try again.',
                    ], 429);
                }),
            ];
        });

        RateLimiter::for('api-login', function (Request $request) {
            $email = strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinute(60)->by($request->ip())->response(function () {
                    return response()->json([
                        'status' => false,
                        'message' => 'Too many login requests from this network. Please wait a minute and try again.',
                    ], 429);
                }),
                Limit::perMinute(10)->by($email ?: $request->ip())->response(function () {
                    return response()->json([
                        'status' => false,
                        'message' => 'Too many login attempts. Please wait a minute and try again.',
                    ], 429);
                }),
            ];
        });

        RateLimiter::for('api-send-otp', function (Request $request) {
            $email = strtolower(trim((string) $request->input('email')));

            return [
                Limit::perMinute(30)->by($request->ip())->response(function () {
                    return response()->json([
                        'status' => false,
                        'message' => 'Too many requests from this network. Please wait a minute and try again.',
                    ], 429);
                }),
                Limit::perMinute(5)->by($email ?: $request->ip())->response(function () {
                    return response()->json([
                        'status' => false,
                        'message' => 'Too many OTP requests for this account. Please wait a minute and try again.',
                    ], 429);
                }),
            ];
        });

        RateLimiter::for('messaging-send', function (Request $request) {
            $key = $request->user()?->id ?: $request->ip();

            return Limit::perMinute(60)->by('msg-send:'.$key)->response(function () {
                return response()->json([
                    'success' => false,
                    'message' => 'You are sending messages too quickly. Please wait a moment and try again.',
                ], 429);
            });
        });

        // Reports and appeals: enough for genuine use, too few for mass-report campaigns.
        RateLimiter::for('safety-report', function (Request $request) {
            $key = 'safety-report:'.($request->user()?->id ?: $request->ip());
            $tooMany = fn () => response()->json([
                'success' => false,
                'message' => 'You have sent a lot of reports recently. Please wait a while before reporting again.',
            ], 429);

            return [
                Limit::perMinute(5)->by($key.':minute')->response($tooMany),
                Limit::perHour(20)->by($key.':hour')->response($tooMany),
            ];
        });

        RateLimiter::for('messaging-action', function (Request $request) {
            $key = $request->user()?->id ?: $request->ip();

            return Limit::perMinute(120)->by('msg-act:'.$key)->response(function () {
                return response()->json([
                    'success' => false,
                    'message' => 'Too many messaging requests. Please slow down and try again.',
                ], 429);
            });
        });
    }
}
