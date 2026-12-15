<?php

use App\Http\Middleware\CheckActiveSession;
use App\Http\Middleware\EnsureProfileCompleted;
use App\Http\Middleware\EnsureSetupChecklistCompleted;
use App\Http\Middleware\EnsureTrustedSession;
use App\Http\Middleware\EnsureVerifiedUser;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ThrottleRequestsPerRoute;
use App\Http\Middleware\VerifyRevenueCatWebhook;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        [
            'prefix' => 'api',
            'middleware' => ['api', 'auth:api', 'active_session'],
        ]
    )

    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->append(SecurityHeaders::class);
        $middleware->append(HandleCors::class);
        $middleware->validateCsrfTokens(except: [
            'preview/*',
            'webhooks/*',
        ]);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
            'profile_completed' => EnsureProfileCompleted::class,
            'setup_completed' => EnsureSetupChecklistCompleted::class,
            'verified_user' => EnsureVerifiedUser::class,
            'active_session' => CheckActiveSession::class,
            'trusted_session' => EnsureTrustedSession::class,
            'verify_revenuecat_webhook' => VerifyRevenueCatWebhook::class,
            'throttle' => ThrottleRequestsPerRoute::class,
        ]);
        // for admin login redirection--------
        $middleware->redirectGuestsTo('admin/login');

        $middleware->redirectUsersTo('admin/academia/universities');
        // -------------------------------
    })

    ->withExceptions(function (Exceptions $exceptions): void {

        $exceptions->render(function (AuthenticationException $e, $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => 'Unauthenticated',
                ], 401);
            }
        });

        $exceptions->render(function (AccessDeniedHttpException $e, $request) {
            if ($request->is('api/*')) {
                return response()->json([
                    'message' => 'Forbidden',
                ], 403);
            }
        });
    })->create();
