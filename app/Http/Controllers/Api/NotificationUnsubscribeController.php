<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Notifications\NotificationPreferences;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The unsubscribe link in alert emails. It needs no sign-in: the link is signed for one
 * member and one category. Opening it (GET) turns the category's email off and shows the
 * confirmation page; mail apps' one-click button (POST, RFC 8058) does the same silently.
 */
class NotificationUnsubscribeController extends Controller
{
    public function __invoke(Request $request, NotificationPreferences $preferences, int $user, string $category): RedirectResponse|JsonResponse
    {
        $member = User::query()->find($user);

        if ($member && $preferences->canUnsubscribe($category)) {
            $preferences->unsubscribeFromEmail($member, $category);
        }

        if ($request->isMethod('post')) {
            return response()->json(['success' => true]);
        }

        $topic = (string) config("notifications.categories.$category.label", 'these emails');

        return redirect()->away(
            rtrim((string) config('app.frontend_url'), '/').'/unsubscribed?'.http_build_query(['topic' => $topic])
        );
    }
}
