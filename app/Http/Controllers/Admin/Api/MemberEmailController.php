<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendOfferAnnouncement;
use App\Models\MemberEmail;
use App\Models\MemberEmailRecipient;
use App\Notifications\OfferAnnouncementNotification;
use App\Services\Notifications\BulkEmailBudget;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;

/**
 * Admin: email members about membership news and offers. Only members who turned on
 * "Premium features and offers" receive it; each email has a one-click unsubscribe link.
 * Every real send is kept, with the members it reached, so admins can look back on it.
 */
class MemberEmailController extends Controller
{
    public function offerAudience(BulkEmailBudget $budget): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'recipients' => SendOfferAnnouncement::audience()->count(),
                'daily_limit' => $budget->limit(),
                'remaining_today' => $budget->remainingToday(),
            ],
        ]);
    }

    /**
     * The offer email as members will see it, rendered from the same template as the real
     * send, so the admin can check it while writing. Nothing is sent. The footer's
     * unsubscribe link points to the settings page, so clicking it in the preview changes
     * nothing.
     */
    public function previewOffer(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['nullable', 'string', 'max:150'],
            'heading' => ['nullable', 'string', 'max:150'],
            'message' => ['nullable', 'string', 'max:5000'],
            'button_label' => ['nullable', 'string', 'max:40'],
            'button_url' => ['nullable', 'string', 'max:500'],
        ]);

        $buttonUrl = trim((string) ($validated['button_url'] ?? ''));
        $buttonIsValid = str_starts_with($buttonUrl, 'https://') && filter_var($buttonUrl, FILTER_VALIDATE_URL) !== false;

        $mail = (new OfferAnnouncementNotification(
            trim((string) ($validated['subject'] ?? '')),
            trim((string) ($validated['heading'] ?? '')),
            trim((string) ($validated['message'] ?? '')),
            trim((string) ($validated['button_label'] ?? '')) ?: null,
            $buttonIsValid ? $buttonUrl : null,
        ))->toMail((object) ['first_name' => $request->user()->first_name]);

        return response()->json([
            'success' => true,
            'data' => [
                'subject' => $mail->subject,
                'html' => (string) $mail->render(),
                'button_url_invalid' => $buttonUrl !== '' && ! $buttonIsValid,
            ],
        ]);
    }

    public function sendOffer(Request $request, BulkEmailBudget $budget): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:150'],
            'heading' => ['required', 'string', 'max:150'],
            'message' => ['required', 'string', 'max:5000'],
            'button_label' => ['nullable', 'string', 'max:40'],
            'button_url' => ['nullable', 'url:https', 'max:500'],
            'test' => ['sometimes', 'boolean'],
        ]);

        $notification = new OfferAnnouncementNotification(
            $validated['subject'],
            $validated['heading'],
            $validated['message'],
            $validated['button_label'] ?? null,
            $validated['button_url'] ?? null,
        );

        if ($request->boolean('test')) {
            Notification::route('mail', $request->user()->email)->notify($notification);

            return response()->json([
                'success' => true,
                'message' => 'Test email sent to '.$request->user()->email.'.',
            ]);
        }

        $recipients = SendOfferAnnouncement::audience()->count();
        $today = min($recipients, $budget->remainingToday());

        $memberEmail = MemberEmail::create([
            'sent_by' => $request->user()->id,
            'subject' => $validated['subject'],
            'heading' => $validated['heading'],
            'message' => $validated['message'],
            'button_label' => $validated['button_label'] ?? null,
            'button_url' => $validated['button_url'] ?? null,
            'status' => MemberEmail::STATUS_SENDING,
            'recipient_count' => $recipients,
        ]);
        SendOfferAnnouncement::dispatch($memberEmail);

        return response()->json([
            'success' => true,
            'message' => $today < $recipients
                ? "Sending to {$recipients} members: {$today} today, the rest over the next days (daily email limit)."
                : "Sending to {$recipients} members who agreed to offer emails.",
            'data' => ['id' => $memberEmail->id, 'recipients' => $recipients, 'today' => $today],
        ]);
    }

    /**
     * Emails admins sent to members, newest first.
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 10), 1), 50);
        $emails = MemberEmail::query()->with('sender:id,first_name,last_name')->latest('id')->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $emails->getCollection()->map(fn (MemberEmail $email): array => $this->summary($email)),
            'pagination' => $this->pagination($emails),
        ]);
    }

    /**
     * One sent email with its content, rendered as members received it.
     */
    public function show(Request $request, MemberEmail $memberEmail): JsonResponse
    {
        $memberEmail->load('sender:id,first_name,last_name');
        $mail = $memberEmail->toNotification()->toMail((object) ['first_name' => $request->user()->first_name]);

        return response()->json([
            'success' => true,
            'data' => $this->summary($memberEmail) + [
                'heading' => $memberEmail->heading,
                'message' => $memberEmail->message,
                'button_label' => $memberEmail->button_label,
                'button_url' => $memberEmail->button_url,
                'html' => (string) $mail->render(),
            ],
        ]);
    }

    /**
     * The members a sent email reached, most recent first.
     */
    public function recipients(Request $request, MemberEmail $memberEmail): JsonResponse
    {
        $perPage = min(max($request->integer('per_page', 20), 1), 100);
        $search = trim((string) $request->input('search', ''));

        $recipients = $memberEmail->recipients()
            ->with('user:id,first_name,last_name,email')
            ->when($search !== '', fn ($query) => $query->whereHas('user', fn ($user) => $user->where(fn ($match) => $match
                ->where('first_name', 'like', "%{$search}%")
                ->orWhere('last_name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%"))))
            ->latest('id')
            ->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $recipients->getCollection()->map(fn (MemberEmailRecipient $recipient): array => [
                'user_id' => $recipient->user_id,
                'name' => trim(($recipient->user?->first_name ?? '').' '.($recipient->user?->last_name ?? '')),
                'email' => $recipient->user?->email,
                'sent_at' => $recipient->sent_at->toIso8601String(),
            ]),
            'pagination' => $this->pagination($recipients),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(MemberEmail $email): array
    {
        return [
            'id' => $email->id,
            'subject' => $email->subject,
            'status' => $email->status,
            'recipient_count' => $email->recipient_count,
            'sent_count' => $email->sent_count,
            'sent_by' => $email->sender
                ? trim($email->sender->first_name.' '.$email->sender->last_name)
                : null,
            'created_at' => $email->created_at?->toIso8601String(),
            'next_batch_at' => $email->next_batch_at?->toIso8601String(),
            'finished_at' => $email->finished_at?->toIso8601String(),
        ];
    }

    /**
     * @param  LengthAwarePaginator<int, Model>  $page
     * @return array<string, int|null>
     */
    private function pagination(LengthAwarePaginator $page): array
    {
        return [
            'current_page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'last_page' => $page->lastPage(),
            'from' => $page->firstItem(),
            'to' => $page->lastItem(),
        ];
    }
}
