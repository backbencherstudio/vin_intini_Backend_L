<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateNotificationPreferencesRequest;
use App\Services\Notifications\NotificationPreferences;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Settings > Notifications: which categories reach the member on which channel.
 * Notifications already delivered stay in the member's notification list; a change
 * applies to what is sent from then on.
 */
class NotificationPreferenceController extends Controller
{
    public function __construct(private readonly NotificationPreferences $preferences) {}

    public function index(Request $request): JsonResponse
    {
        return $this->settingsResponse($request);
    }

    public function update(UpdateNotificationPreferencesRequest $request): JsonResponse
    {
        $this->preferences->update($request->user(), $request->validated('preferences'));

        return $this->settingsResponse($request, 'Notification settings saved.');
    }

    private function settingsResponse(Request $request, ?string $message = null): JsonResponse
    {
        return response()->json(array_filter([
            'success' => true,
            'message' => $message,
            'data' => [
                'channels' => collect(config('notifications.channels'))
                    ->map(fn (array $channel, string $key): array => ['key' => $key] + $channel)
                    ->values(),
                'categories' => $this->preferences->forMember($request->user()),
            ],
        ], fn ($value): bool => $value !== null));
    }
}
