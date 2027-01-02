<?php

declare(strict_types=1);

use App\Http\Controllers\Admin\Api\AcademiaController;
use App\Http\Controllers\Admin\Api\AdCampaignAdminController;
use App\Http\Controllers\Admin\Api\AdminDashboardController;
use App\Http\Controllers\Admin\Api\BoostPackageAdminController;
use App\Http\Controllers\Admin\Api\CityAdminController;
use App\Http\Controllers\Admin\Api\CompanyController;
use App\Http\Controllers\Admin\Api\ContactUsController;
use App\Http\Controllers\Admin\Api\GroupManagementController;
use App\Http\Controllers\Admin\Api\IndustryCategoryController;
use App\Http\Controllers\Admin\Api\InstitutionReportController;
use App\Http\Controllers\Admin\Api\IntegrationSettingController;
use App\Http\Controllers\Admin\Api\JobManagementController;
use App\Http\Controllers\Admin\Api\MemberEmailController;
use App\Http\Controllers\Admin\Api\ModerationAppealController;
use App\Http\Controllers\Admin\Api\PageController;
use App\Http\Controllers\Admin\Api\PartnerManagementController;
use App\Http\Controllers\Admin\Api\PlanController;
use App\Http\Controllers\Admin\Api\PlatformContentController;
use App\Http\Controllers\Admin\Api\PostBaccalaureateController;
use App\Http\Controllers\Admin\Api\PostManagementController;
use App\Http\Controllers\Admin\Api\ProductManagementController;
use App\Http\Controllers\Admin\Api\PublicationManagementController;
use App\Http\Controllers\Admin\Api\SkillController;
use App\Http\Controllers\Admin\Api\SubscriptionManagementController;
use App\Http\Controllers\Admin\Api\TransactionController;
use App\Http\Controllers\Admin\Api\UserAccountAccessController;
use App\Http\Controllers\Admin\Api\UserInsightsController;
use App\Http\Controllers\Admin\Api\UserManagementController;
use App\Http\Controllers\Admin\Api\UserReportController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')->group(function (): void {
    // Admin Dashboard
    Route::get('/dashboard', [AdminDashboardController::class, 'index']);

    // Admin bell: Trust & Safety alerts (new reports, appeals). Only admin-audience rows.
    Route::prefix('notifications')->group(function (): void {
        Route::get('/', [NotificationController::class, 'index'])->defaults('audience', 'admin');
        Route::get('unread-count', [NotificationController::class, 'unreadCount'])->defaults('audience', 'admin');
        Route::post('mark-all-as-read', [NotificationController::class, 'markAllAsRead'])->defaults('audience', 'admin');
        Route::post('{notificationId}/mark-as-read', [NotificationController::class, 'markAsRead'])->defaults('audience', 'admin');
        Route::delete('{notificationId}', [NotificationController::class, 'delete'])->defaults('audience', 'admin');
        Route::delete('/', [NotificationController::class, 'deleteAll'])->defaults('audience', 'admin');
    });

    // Offer emails to members who agreed to them (Premium features and offers).
    Route::get('/member-emails', [MemberEmailController::class, 'index']);
    Route::get('/member-emails/{memberEmail}', [MemberEmailController::class, 'show'])->whereNumber('memberEmail');
    Route::get('/member-emails/{memberEmail}/recipients', [MemberEmailController::class, 'recipients'])->whereNumber('memberEmail');
    Route::get('/member-emails/offer/audience', [MemberEmailController::class, 'offerAudience']);
    Route::post('/member-emails/offer/preview', [MemberEmailController::class, 'previewOffer'])->middleware('throttle:120,1');
    Route::post('/member-emails/offer', [MemberEmailController::class, 'sendOffer'])->middleware('throttle:10,1');

    // Admin password update
    Route::post('/update-password', [UserController::class, 'updatePass'])->middleware('trusted_session');

    // Integration settings routes
    Route::get('/integrations', [IntegrationSettingController::class, 'index']);
    Route::post('/integrations', [IntegrationSettingController::class, 'update']);

    // Plan routes
    Route::get('/plans', [PlanController::class, 'index']);
    Route::post('/plans/reorder', [PlanController::class, 'reorder']);
    Route::get('/plans/{plan}', [PlanController::class, 'show']);
    Route::get('/plan-features', [PlanController::class, 'features']);
    Route::post('/plans/create', [PlanController::class, 'store']);
    Route::patch('/plans/{plan}', [PlanController::class, 'update']);
    Route::patch('/plans/{plan}/status', [PlanController::class, 'toggleStatus']);
    Route::delete('/plans/{plan}', [PlanController::class, 'destroy']);

    // Boost package routes
    Route::get('/boost-packages', [BoostPackageAdminController::class, 'index']);
    Route::post('/boost-packages/reorder', [BoostPackageAdminController::class, 'reorder']);
    Route::get('/boost-packages/{boost_package}/show', [BoostPackageAdminController::class, 'show']);
    Route::post('/boost-packages/store', [BoostPackageAdminController::class, 'store']);
    Route::patch('/boost-packages/{boost_package}/update', [BoostPackageAdminController::class, 'update']);
    Route::patch('/boost-packages/{boost_package}/status', [BoostPackageAdminController::class, 'toggleStatus']);
    Route::delete('/boost-packages/{boost_package}/delete', [BoostPackageAdminController::class, 'destroy']);

    // Boost system settings (custom slider, new release, pause policy)
    Route::get('/boost-settings', [BoostPackageAdminController::class, 'getSettings']);
    Route::match(['patch', 'put'], '/boost-settings', [BoostPackageAdminController::class, 'updateSettings']);

    // Boost campaigns management (Overview + Pause / Resume / Cancel)
    Route::get('/boost-campaigns', [AdCampaignAdminController::class, 'index']);
    Route::get('/boost-campaigns/{id}', [AdCampaignAdminController::class, 'show'])->whereNumber('id');
    Route::post('/boost-campaigns/{id}/pause', [AdCampaignAdminController::class, 'pause'])->whereNumber('id');
    Route::post('/boost-campaigns/{id}/resume', [AdCampaignAdminController::class, 'resume'])->whereNumber('id');
    Route::post('/boost-campaigns/{id}/cancel', [AdCampaignAdminController::class, 'cancel'])->whereNumber('id');

    // Transaction routes
    Route::get('/transactions', [TransactionController::class, 'index']);
    Route::get('/transactions/overview', [TransactionController::class, 'overview']);
    Route::get('/transactions/export', [TransactionController::class, 'export']);
    Route::get('/transactions/{id}', [TransactionController::class, 'show'])->whereNumber('id');

    // Subscription management routes
    Route::get('/subscriptions', [SubscriptionManagementController::class, 'index']);
    Route::get('/subscriptions/overview', [SubscriptionManagementController::class, 'overview']);
    Route::post('/subscriptions/{subscription}/cancel', [SubscriptionManagementController::class, 'cancel']);
    Route::post('/subscriptions/{subscription}/resume', [SubscriptionManagementController::class, 'resume']);
    // A plan given without payment; switched off through /subscriptions/{subscription}/cancel.
    Route::post('/users/{user}/complimentary-plan', [SubscriptionManagementController::class, 'grantComplimentary']);

    // User Management
    Route::prefix('user-manage')->group(function (): void {
        Route::get('overview', [UserManagementController::class, 'overview']);
        Route::get('users', [UserManagementController::class, 'index']);
        Route::get('users/export', [UserManagementController::class, 'export'])->middleware('throttle:10,1');
        Route::get('users/{id}', [UserManagementController::class, 'show'])->whereNumber('id');
        Route::post('users/{id}/toggle-suspend', [UserManagementController::class, 'toggleSuspend'])->whereNumber('id');
        Route::post('users/{id}/onboarding-reminder', [UserManagementController::class, 'sendOnboardingReminder'])->whereNumber('id');
        Route::delete('users/{id}/incomplete-signup', [UserManagementController::class, 'removeIncompleteSignup'])->whereNumber('id');
        // Account recovery: the member finishes every change from their own inbox.
        Route::middleware('throttle:30,1')->group(function (): void {
            Route::post('users/{id}/password-reset', [UserAccountAccessController::class, 'sendPasswordReset'])->whereNumber('id');
            Route::post('users/{id}/sign-out-everywhere', [UserAccountAccessController::class, 'signOutEverywhere'])->whereNumber('id');
            Route::post('users/{id}/email-change', [UserAccountAccessController::class, 'requestEmailChange'])->whereNumber('id');
            Route::delete('users/{id}/email-change', [UserAccountAccessController::class, 'cancelEmailChange'])->whereNumber('id');
        });
        Route::get('users/{id}/insights/{section}', [UserInsightsController::class, 'show'])
            ->whereNumber('id')
            ->whereIn('section', UserInsightsController::SECTIONS);
        Route::get('leave-request', [UserManagementController::class, 'getDeletedAccountLogs']);
        // Content from deleted accounts, held by the platform until an admin gives it a new owner.
        Route::get('platform-content', [PlatformContentController::class, 'index']);
        Route::post('platform-content/{type}/{id}/transfer', [PlatformContentController::class, 'transfer'])
            ->whereIn('type', ['group', 'company', 'publication'])
            ->whereNumber('id');
        Route::post('platform-content/group/{id}/admins', [PlatformContentController::class, 'makeGroupAdmin'])->whereNumber('id');
        Route::get('reports', [UserReportController::class, 'index']);
        Route::get('reports/moderators', [UserReportController::class, 'moderators']);
        Route::post('reports/bulk', [UserReportController::class, 'bulk']);
        Route::post('reports/{id}/assign', [UserReportController::class, 'assign'])->whereNumber('id');
        Route::get('reports/{id}', [UserReportController::class, 'show'])->whereNumber('id');
        Route::patch('reports/{id}/status', [UserReportController::class, 'updateStatus'])->whereNumber('id');
        Route::patch('reports/{id}/note', [UserReportController::class, 'updateNote'])->whereNumber('id');
        Route::delete('reports/{id}', [UserReportController::class, 'destroy'])->whereNumber('id');
        Route::get('appeals', [ModerationAppealController::class, 'index']);
        Route::post('appeals/{id}/decide', [ModerationAppealController::class, 'decide'])->whereNumber('id');
    });

    // Group Management (member-created groups)
    Route::prefix('groups')->group(function (): void {
        Route::get('/', [GroupManagementController::class, 'index']);
        Route::get('{id}', [GroupManagementController::class, 'show'])->whereNumber('id');
        Route::get('{id}/members', [GroupManagementController::class, 'members'])->whereNumber('id');
        Route::post('{id}/suspend', [GroupManagementController::class, 'suspend'])->whereNumber('id');
        Route::post('{id}/restore', [GroupManagementController::class, 'restore'])->whereNumber('id');
    });

    // Partners (Pro Industry Companies) Management
    Route::prefix('partners')->group(function (): void {
        Route::get('/', [PartnerManagementController::class, 'index']);
        Route::get('{id}', [PartnerManagementController::class, 'show']);
        Route::post('{id}/toggle-pause', [PartnerManagementController::class, 'togglePause']);
    });

    // Publications Management
    Route::prefix('publications')->group(function (): void {
        Route::get('/', [PublicationManagementController::class, 'index']);
        Route::post('/', [PublicationManagementController::class, 'store']);
        Route::get('{id}', [PublicationManagementController::class, 'show']);
        Route::match(['put', 'post'], '{id}/update', [PublicationManagementController::class, 'update']);
        Route::post('{id}/toggle-status', [PublicationManagementController::class, 'toggleStatus']);
        Route::post('{id}/toggle-boost', [PublicationManagementController::class, 'toggleBoost']);
        Route::delete('{id}', [PublicationManagementController::class, 'destroy']);
    });

    // Post Management (user, group & company newsfeed posts)
    Route::prefix('posts')->group(function (): void {
        Route::get('/', [PostManagementController::class, 'index']);
        Route::get('/overview', [PostManagementController::class, 'overview']);
        Route::post('/bulk', [PostManagementController::class, 'bulk']);
        Route::delete('/comments/{commentId}', [PostManagementController::class, 'destroyComment'])->whereNumber('commentId');
        Route::delete('/replies/{replyId}', [PostManagementController::class, 'destroyReply'])->whereNumber('replyId');
        Route::get('/{id}', [PostManagementController::class, 'show'])->whereNumber('id');
        Route::patch('/{id}', [PostManagementController::class, 'update'])->whereNumber('id');
        Route::post('/{id}/hide', [PostManagementController::class, 'hide'])->whereNumber('id');
        Route::post('/{id}/restore', [PostManagementController::class, 'restore'])->whereNumber('id');
        Route::delete('/{id}', [PostManagementController::class, 'destroy'])->whereNumber('id');
        Route::get('/{id}/comments', [PostManagementController::class, 'comments'])->whereNumber('id');
    });

    // Academia Management
    Route::prefix('academia')->group(function (): void {
        // State
        Route::get('state', [AcademiaController::class, 'getState']);

        // Universities
        Route::get('universities', [AcademiaController::class, 'indexUniversities']);
        Route::post('university/create', [AcademiaController::class, 'storeUniversity']);
        Route::put('university/update/{id}', [AcademiaController::class, 'updateUniversity']);
        Route::delete('university/delete/{id}', [AcademiaController::class, 'destroyUniversity']);

        // Residencies
        Route::get('residencies', [AcademiaController::class, 'indexResidencies']);
        Route::post('residency/create', [AcademiaController::class, 'storeResidency']);
        Route::put('residency/update/{id}', [AcademiaController::class, 'updateResidency']);
        Route::delete('residency/delete/{id}', [AcademiaController::class, 'destroyResidency']);

        // Facilities
        Route::get('facilities', [AcademiaController::class, 'indexFacilities']);
        Route::post('facility/create', [AcademiaController::class, 'storeFacility']);
        Route::put('facility/update/{id}', [AcademiaController::class, 'updateFacility']);
        Route::delete('facility/delete/{id}', [AcademiaController::class, 'destroyFacility']);

        // Employment / Jobs
        Route::get('jobs', [AcademiaController::class, 'indexJobs']);
        Route::post('job/create', [AcademiaController::class, 'storeJob']);
        Route::put('job/update/{id}', [AcademiaController::class, 'updateJob']);
        Route::delete('job/delete/{id}', [AcademiaController::class, 'destroyJob']);

        // Post-Baccalaureate Categories & Programs
        Route::get('post-baccalaureate/categories', [PostBaccalaureateController::class, 'indexCategories']);
        Route::post('post-baccalaureate/category/create', [PostBaccalaureateController::class, 'storeCategory']);
        Route::put('post-baccalaureate/category/update/{id}', [PostBaccalaureateController::class, 'updateCategory']);
        Route::patch('post-baccalaureate/categories/reorder', [PostBaccalaureateController::class, 'reorderCategories']);
        Route::delete('post-baccalaureate/category/delete/{id}', [PostBaccalaureateController::class, 'destroyCategory']);

        Route::get('post-baccalaureate', [PostBaccalaureateController::class, 'indexPrograms']);
        Route::post('post-baccalaureate/create', [PostBaccalaureateController::class, 'storeProgram']);
        Route::put('post-baccalaureate/update/{id}', [PostBaccalaureateController::class, 'updateProgram']);
        Route::delete('post-baccalaureate/delete/{id}', [PostBaccalaureateController::class, 'destroyProgram']);
    });

    // Institution Report
    Route::get('institution-report', [InstitutionReportController::class, 'institutionReport']);
    Route::post('institution-report', [InstitutionReportController::class, 'store']);
    Route::get('institution-report/students/{id}', [InstitutionReportController::class, 'showStudents']);
    Route::patch('institution-report/{id}/status', [InstitutionReportController::class, 'updateStatus'])->whereNumber('id');
    Route::patch('institution-report/{id}', [InstitutionReportController::class, 'rename'])->whereNumber('id');
    Route::post('institution-report/{id}/merge', [InstitutionReportController::class, 'merge'])->whereNumber('id');
    Route::delete('institution-report/{id}', [InstitutionReportController::class, 'destroy'])->whereNumber('id');

    // Experience Organizations
    Route::get('experience-companies', [CompanyController::class, 'index']);
    Route::post('experience-companies', [CompanyController::class, 'store']);
    Route::patch('experience-companies/{id}/status', [CompanyController::class, 'updateStatus'])->whereNumber('id');
    Route::patch('experience-companies/{id}', [CompanyController::class, 'rename'])->whereNumber('id');
    Route::post('experience-companies/{id}/merge', [CompanyController::class, 'merge'])->whereNumber('id');
    Route::delete('experience-companies/{id}', [CompanyController::class, 'destroy'])->whereNumber('id');

    // Master Data: Skills
    Route::get('skills', [SkillController::class, 'index']);
    Route::post('skills', [SkillController::class, 'store']);
    Route::patch('skills/{id}/status', [SkillController::class, 'updateStatus'])->whereNumber('id');
    Route::patch('skills/{id}', [SkillController::class, 'rename'])->whereNumber('id');
    Route::post('skills/{id}/merge', [SkillController::class, 'merge'])->whereNumber('id');
    Route::delete('skills/{id}', [SkillController::class, 'destroy'])->whereNumber('id');

    // Contact Us
    Route::prefix('contact-us')->group(function (): void {
        Route::get('/', [ContactUsController::class, 'getContactUs']);
        Route::get('/{id}', [ContactUsController::class, 'show'])->whereNumber('id');
        Route::patch('/{id}/status', [ContactUsController::class, 'markStatus'])->whereNumber('id');
        Route::patch('/{id}/note', [ContactUsController::class, 'updateAdminNote'])->whereNumber('id');
        Route::delete('/{id}', [ContactUsController::class, 'destroy'])->whereNumber('id');
    });

    // Categories & Sections
    Route::prefix('categories')->group(function (): void {
        // Psychology section
        Route::get('psychology', [IndustryCategoryController::class, 'psychology']);
        Route::post('psychology/create', [IndustryCategoryController::class, 'storeSection']);
        Route::put('psychology/update/{id}', [IndustryCategoryController::class, 'updateSection']);

        // Neuroscience section
        Route::get('neuroscience', [IndustryCategoryController::class, 'neuroscience']);
        Route::post('neuroscience/create', [IndustryCategoryController::class, 'storeNeuroSection']);
        Route::put('neuroscience/update/{id}', [IndustryCategoryController::class, 'updateNeuroSection']);

        // Remove section
        Route::delete('section/delete/{id}', [IndustryCategoryController::class, 'destroySection']);
        Route::post('section/reorder', [IndustryCategoryController::class, 'reorderSections']);
        Route::patch('section/toggle-status/{id}', [IndustryCategoryController::class, 'toggleSectionStatus']);

        // Sub Tabs / Categories
        Route::post('sub-category/reorder', [IndustryCategoryController::class, 'reorderSubcategories']);
        Route::patch('sub-category/toggle-status/{id}', [IndustryCategoryController::class, 'toggleSubcategoryStatus']);
        Route::post('sub-category/create', [IndustryCategoryController::class, 'storeSubCategory']);
        Route::put('sub-category/update/{id}', [IndustryCategoryController::class, 'updateSubCategory']);
        Route::delete('sub-category/delete/{id}', [IndustryCategoryController::class, 'destroySubCategory']);

        // Backward compatibility for typo
        Route::post('sub-cateroy/create', [IndustryCategoryController::class, 'storeSubCategory']);
        Route::put('sub-cateroy/update/{id}', [IndustryCategoryController::class, 'updateSubCategory']);
        Route::delete('sub-cateroy/delete/{id}', [IndustryCategoryController::class, 'destroySubCategory']);
    });

    // Products Management (Psychology & Neuroscience: Biotechnology & Psychotropics)
    Route::prefix('products')->group(function (): void {
        Route::get('/', [ProductManagementController::class, 'index']);
        Route::get('/verified-industries', [ProductManagementController::class, 'verifiedIndustries']);
        Route::post('/create', [ProductManagementController::class, 'store']);
        Route::get('/{id}', [ProductManagementController::class, 'show']);
        Route::match(['put', 'post'], '/{id}/update', [ProductManagementController::class, 'update']);
        Route::patch('/{id}/status', [ProductManagementController::class, 'updateStatus']);
        Route::post('/{id}/reject', [ProductManagementController::class, 'reject']);
        Route::delete('/{id}/delete', [ProductManagementController::class, 'destroy']);
    });

    // Job Management (Psychology & Neuroscience)
    Route::prefix('jobs')->group(function (): void {
        Route::get('/', [JobManagementController::class, 'index']);
        Route::get('/verified-industries', [JobManagementController::class, 'verifiedIndustries']);
        Route::post('/create', [JobManagementController::class, 'store']);
        Route::get('/{id}', [JobManagementController::class, 'show']);
        Route::match(['put', 'post'], '/{id}/update', [JobManagementController::class, 'update']);
        Route::patch('/{id}/status', [JobManagementController::class, 'updateStatus']);
        Route::post('/{id}/reject', [JobManagementController::class, 'reject']);
        Route::delete('/{id}/delete', [JobManagementController::class, 'destroy']);
        Route::get('/{id}/applicants', [JobManagementController::class, 'applicants']);
        Route::patch('/{jobId}/applicants/{applicationId}/status', [JobManagementController::class, 'updateApplicantStatus']);
    });

    // Pages
    Route::get('/pages/{slug}', [PageController::class, 'getPageData']);
    Route::put('/pages/{slug}', [PageController::class, 'update']);

    // Locations / Cities Management
    Route::prefix('cities')->group(function (): void {
        Route::get('/', [CityAdminController::class, 'index']);
        Route::get('/states', [CityAdminController::class, 'states']);
        Route::post('/', [CityAdminController::class, 'store']);
        Route::get('/{city}', [CityAdminController::class, 'show'])->whereNumber('city');
        Route::match(['put', 'patch'], '/{city}', [CityAdminController::class, 'update'])->whereNumber('city');
        Route::delete('/{city}', [CityAdminController::class, 'destroy'])->whereNumber('city');
    });
});
