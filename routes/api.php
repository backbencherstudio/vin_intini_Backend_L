<?php

declare(strict_types=1);

use App\Http\Controllers\Admin\IndustryApiController;
use App\Http\Controllers\Admin\PagesController;
use App\Http\Controllers\Api\AcademiaController;
use App\Http\Controllers\Api\ContactUsController;
use App\Http\Controllers\Api\JobApplicationResumeController;
use App\Http\Controllers\Api\NotificationUnsubscribeController;
use App\Http\Controllers\Api\ProductBoostController;
use App\Http\Controllers\Api\PublicPlanController;
use App\Http\Controllers\Api\RevenueCatWebhookController;
use App\Http\Controllers\Api\StripeWebhookController;
use Illuminate\Support\Facades\Route;

// Public Static & Information Pages
Route::post('/contact-submit', [ContactUsController::class, 'store'])->middleware('throttle:5,1');
Route::get('/pages/{slug}', [PagesController::class, 'getPageData']);
Route::get('/partners', [IndustryApiController::class, 'getAllPartners']);
Route::get('/public/plans', [PublicPlanController::class, 'index'])->middleware('throttle:60,1');

// Applicants' CVs: opened through the short-lived signed link the application endpoints hand out.
Route::get('/job-applications/{application}/resume', [JobApplicationResumeController::class, 'show'])
    ->whereNumber('application')
    ->middleware(['signed:relative', 'throttle:60,1'])
    ->name('job-applications.resume');
Route::get('/job-applications/{application}/attachments/{attachment}', [JobApplicationResumeController::class, 'attachment'])
    ->whereNumber(['application', 'attachment'])
    ->middleware(['signed:relative', 'throttle:60,1'])
    ->name('job-applications.attachment');

// One-click unsubscribe from alert emails: signed per member and category, no sign-in.
// POST is the mail apps' one-click button (RFC 8058).
Route::match(['get', 'post'], '/notifications/unsubscribe/{user}/{category}', NotificationUnsubscribeController::class)
    ->whereNumber('user')
    ->middleware(['signed:relative', 'throttle:30,1'])
    ->name('notifications.unsubscribe');

// Public Webhooks
Route::post('/webhooks/stripe', [StripeWebhookController::class, 'handle']);
Route::post('/webhooks/revenuecat', [RevenueCatWebhookController::class, 'handle'])
    ->middleware('verify_revenuecat_webhook');

// Universal Ad Tracking (Client-side verified IAB impressions & clicks)
Route::post('/advertisements/impressions', [ProductBoostController::class, 'recordImpressions']);
Route::post('/advertisements/{id}/click', [ProductBoostController::class, 'recordClick']);

// Public Geography Lookup (States & Cities for registration, filters, job creation, admin)
Route::get('/states', [AcademiaController::class, 'getStates']);
Route::get('/states/{code}', [AcademiaController::class, 'getStateDetails']);
Route::get('/states/{code}/cities', [AcademiaController::class, 'getCities']);

// Authentication Routes (Public & Authenticated 2FA/Session Lifecycle)
require __DIR__.'/api/auth.php';

// Protected Endpoints
Route::middleware(['auth:api', 'active_session'])->group(function (): void {
    // Authenticated User Features
    Route::middleware('role:user')->group(function (): void {
        require __DIR__.'/api/user.php';
    });

    // Admin API Endpoints
    Route::middleware('role:admin')->group(function (): void {
        require __DIR__.'/api/admin.php';
    });
});
