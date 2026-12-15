<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Profile\ProfileSetupChecklistService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSetupChecklistCompleted
{
    public function __construct(
        private readonly ProfileSetupChecklistService $setupChecklistService,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated',
            ], 401);
        }

        if ($user->hasRole('admin')) {
            return $next($request);
        }

        $checklist = $this->setupChecklistService->resolveForUser($user);

        if (! ($checklist['is_completed'] ?? false)) {
            return response()->json([
                'success' => false,
                'status' => 'error',
                'code' => 'PROFILE_SETUP_INCOMPLETE',
                'message' => 'Complete your profile setup to perform this action.',
                'setup_checklist' => $checklist,
            ], 403);
        }

        return $next($request);
    }
}
