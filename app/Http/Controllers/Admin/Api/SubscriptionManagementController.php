<?php

namespace App\Http\Controllers\Admin\Api;

use App\Enums\PlanType;
use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Notifications\SubscriptionUpdateNotification;
use App\Services\Billing\RevenueCatException;
use App\Services\Billing\RevenueCatService;
use App\Services\Billing\StripeService;
use App\Services\Billing\SubscriptionNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Stripe\Exception\ApiErrorException;

class SubscriptionManagementController extends Controller
{
    /** Statuses that keep a member's access while the period lasts. */
    private const PAYING_STATUSES = ['active', 'trialing'];

    /** Statuses after which a subscription cannot change again. */
    private const ENDED_STATUSES = ['canceled', 'expired', 'incomplete_expired'];

    public function __construct(
        private readonly StripeService $stripe,
        private readonly RevenueCatService $revenueCat,
        private readonly SubscriptionNotifier $notifier,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['sometimes', 'nullable', 'string', 'max:50'],
            'plan_id' => ['sometimes', 'nullable', 'integer', 'exists:plans,id'],
            'search' => ['sometimes', 'nullable', 'string', 'max:255'],
            'date_from' => ['sometimes', 'nullable', 'date'],
            'date_to' => ['sometimes', 'nullable', 'date'],
            'per_page' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = Subscription::with(['user', 'plan', 'grantedBy'])->latest();

        // "Active" and "Canceling" are what the admin sees: both are active in Stripe, but a
        // canceling one will not renew.
        match ($validated['status'] ?? null) {
            null, '' => null,
            'active' => $query->where('status', 'active')->where('cancel_at_period_end', false),
            'canceling' => $query->where('status', 'active')->where('cancel_at_period_end', true),
            'complimentary' => $query->where('platform', Subscription::PLATFORM_COMPLIMENTARY)->whereIn('status', self::PAYING_STATUSES),
            default => $query->where('status', $validated['status']),
        };

        if (! empty($validated['plan_id'])) {
            $query->where('plan_id', $validated['plan_id']);
        }

        if (! empty($validated['search'])) {
            $query->whereHas('user', function ($q) use ($validated): void {
                $q->whereRaw(
                    "CONCAT(COALESCE(first_name, ''), ' ', COALESCE(last_name, '')) LIKE ?",
                    ['%'.$validated['search'].'%'],
                )
                    ->orWhere('email', 'like', '%'.$validated['search'].'%');
            });
        }

        if (! empty($validated['date_from'])) {
            $query->whereDate('created_at', '>=', $validated['date_from']);
        }

        if (! empty($validated['date_to'])) {
            $query->whereDate('created_at', '<=', $validated['date_to']);
        }

        $subscriptions = $query->paginate($validated['per_page'] ?? 15)->withQueryString();

        $data = $subscriptions->map(function (Subscription $subscription): array {
            $this->stripe->hydrateSubscriptionDates($subscription);

            return [
                'id' => $subscription->id,
                'subscriber' => [
                    'id' => $subscription->user?->id,
                    'name' => trim(($subscription->user->first_name ?? '').' '.($subscription->user->last_name ?? '')),
                    'email' => $subscription->user?->email,
                    'image' => $subscription->user?->profile_image_url,
                ],
                'platform' => match (true) {
                    $subscription->isComplimentary() => 'complimentary',
                    $subscription->platform !== 'revenuecat' => 'stripe',
                    in_array(strtoupper((string) $subscription->store), ['APP_STORE', 'MAC_APP_STORE'], true) => 'app_store',
                    strtoupper((string) $subscription->store) === 'PLAY_STORE' => 'play_store',
                    default => 'app_store_other',
                },
                'plan' => $subscription->plan ? [
                    'name' => $subscription->plan->name,
                    'amount' => $subscription->isComplimentary() ? '0.00' : $subscription->plan->billing_rate,
                    'billing_cycle' => $subscription->plan->billing_cycle,
                ] : null,
                'is_complimentary' => $subscription->isComplimentary(),
                'granted_by' => $subscription->grantedBy ? trim($subscription->grantedBy->first_name.' '.$subscription->grantedBy->last_name) : null,
                'grant_note' => $subscription->grant_note,
                // A failed renewal still being retried: access lasts until then.
                'access_until' => $subscription->graceEndsAt()?->toIso8601String(),
                'status' => $subscription->status,
                'billing_cycle' => $subscription->plan?->billing_cycle,
                'next_billing_date' => $subscription->current_period_end?->toIso8601String(),
                'days_left' => $this->daysLeft($subscription),
                'cancel_at_period_end' => $subscription->cancel_at_period_end,
                'canceled_at' => $subscription->canceled_at?->toIso8601String(),
                'ends_at' => $subscription->ends_at?->toIso8601String(),
                'joined_at' => $subscription->created_at->toIso8601String(),
            ];
        });

        return response()->json([
            'success' => true,
            'data' => $data,
            'pagination' => [
                'current_page' => $subscriptions->currentPage(),
                'last_page' => $subscriptions->lastPage(),
                'per_page' => $subscriptions->perPage(),
                'total' => $subscriptions->total(),
            ],
        ], 200);
    }

    /**
     * Headline numbers for the subscriptions page.
     */
    public function overview(): JsonResponse
    {
        $monthStart = now()->startOfMonth();

        $liveAll = Subscription::query()
            ->whereIn('subscriptions.status', self::PAYING_STATUSES)
            ->where(fn ($query) => $query->whereNull('subscriptions.ends_at')->orWhere('subscriptions.ends_at', '>', now()));

        // Complimentary plans bring no revenue: counted on their own, never as subscribers or MRR.
        $live = (clone $liveAll)->where('subscriptions.platform', '!=', Subscription::PLATFORM_COMPLIMENTARY);

        // Monthly recurring revenue: what live subscriptions bill, with yearly plans spread over 12 months.
        // Scheduled cancellations no longer recur, so they are left out.
        $monthlyRecurringRevenue = (clone $live)
            ->where('subscriptions.cancel_at_period_end', false)
            ->join('plans', 'plans.id', '=', 'subscriptions.plan_id')
            ->sum(DB::raw("CASE WHEN plans.billing_cycle = 'yearly' THEN plans.billing_rate / 12 ELSE plans.billing_rate END"));

        return response()->json([
            'success' => true,
            'data' => [
                'active' => (clone $live)->count(),
                'canceling' => (clone $live)->where('cancel_at_period_end', true)->count(),
                'past_due' => Subscription::where('status', 'past_due')->count(),
                'complimentary' => (clone $liveAll)->where('subscriptions.platform', Subscription::PLATFORM_COMPLIMENTARY)->count(),
                'new_this_month' => Subscription::whereIn('status', [...self::PAYING_STATUSES, 'past_due', 'canceled', 'expired'])
                    ->where('platform', '!=', Subscription::PLATFORM_COMPLIMENTARY)
                    ->where('created_at', '>=', $monthStart)->count(),
                'ended_this_month' => Subscription::whereIn('status', ['canceled', 'expired'])
                    ->where('platform', '!=', Subscription::PLATFORM_COMPLIMENTARY)
                    ->whereBetween('ends_at', [$monthStart, now()])->count(),
                'mrr' => round((float) $monthlyRecurringRevenue, 2),
                'currency' => 'USD',
            ],
        ], 200);
    }

    public function cancel(Subscription $subscription): JsonResponse
    {
        if (in_array($subscription->status, self::ENDED_STATUSES, true)) {
            return response()->json([
                'success' => false,
                'message' => 'This subscription has already ended.',
            ], 422);
        }

        // Switching a complimentary plan off: nothing is billed, so it simply ends now.
        if ($subscription->isComplimentary()) {
            $subscription->update(['status' => 'canceled', 'cancel_at_period_end' => false, 'canceled_at' => now(), 'ends_at' => now()]);
            $this->notifier->ended($subscription, SubscriptionUpdateNotification::ENDED_BY_ADMIN);

            return response()->json([
                'success' => true,
                'message' => 'Complimentary plan switched off. The member is back on Basic.',
                'data' => $subscription->fresh(),
            ], 200);
        }

        if ($subscription->platform === 'stripe') {
            if (! $subscription->provider_subscription_id) {
                return response()->json([
                    'success' => false,
                    'message' => 'This subscription cannot be canceled from here.',
                ], 422);
            }

            // A member who has not paid (a failed renewal or an unfinished first payment) has nothing left
            // to use up, and Stripe would keep retrying the card: end those now. Paid ones run to period end.
            $endNow = in_array($subscription->status, ['past_due', 'unpaid', 'incomplete'], true);

            try {
                $endNow
                    ? $this->stripe->cancelSubscriptionNow($subscription->provider_subscription_id)
                    : $this->stripe->cancelSubscription($subscription->provider_subscription_id, true);
            } catch (ApiErrorException $e) {
                Log::warning('Admin could not cancel a Stripe subscription.', ['subscription_id' => $subscription->id, 'error' => $e->getMessage()]);

                return response()->json([
                    'success' => false,
                    'message' => 'Stripe could not cancel this subscription right now. Please try again in a few minutes.',
                ], 422);
            }

            $subscription->update($endNow
                ? ['status' => 'canceled', 'cancel_at_period_end' => false, 'canceled_at' => now(), 'ends_at' => now()]
                : ['cancel_at_period_end' => true, 'canceled_at' => now(), 'ends_at' => $subscription->current_period_end]);

            $endNow
                ? $this->notifier->ended($subscription, SubscriptionUpdateNotification::ENDED_BY_ADMIN)
                : $this->notifier->cancellationScheduled($subscription, SubscriptionUpdateNotification::BY_ADMIN);

            return response()->json([
                'success' => true,
                'message' => $endNow
                    ? 'Subscription canceled. The card will not be charged again.'
                    : 'Subscription will end on '.($subscription->current_period_end?->format('j M Y') ?? 'the last day of the paid period').' and will not renew.',
                'data' => $subscription->fresh(),
            ], 200);
        }

        if ($subscription->platform === 'revenuecat') {
            $entitlementId = $subscription->plan?->revenuecat_entitlement_identifier;

            if (! $entitlementId) {
                return response()->json([
                    'success' => false,
                    'message' => 'This subscription is not linked to a RevenueCat entitlement.',
                ], 422);
            }

            $appUserId = $subscription->provider_customer_id
                ?? ($subscription->user ? $this->revenueCat->appUserIdFor($subscription->user) : null);

            if (! $appUserId) {
                return response()->json([
                    'success' => false,
                    'message' => 'This subscription has no RevenueCat customer reference.',
                ], 422);
            }

            try {
                $this->revenueCat->revokeEntitlements($appUserId, [$entitlementId]);
            } catch (RevenueCatException $e) {
                Log::warning('Admin could not revoke a RevenueCat entitlement.', ['subscription_id' => $subscription->id, 'error' => $e->getMessage()]);

                return response()->json([
                    'success' => false,
                    'message' => 'RevenueCat could not revoke this subscription right now. Please try again in a few minutes.',
                ], 422);
            }

            $subscription->update([
                'status' => 'canceled',
                'cancel_at_period_end' => false,
                'canceled_at' => now(),
                'ends_at' => now(),
            ]);

            $this->notifier->ended($subscription, SubscriptionUpdateNotification::ENDED_BY_ADMIN);

            return response()->json([
                'success' => true,
                'message' => 'Subscription access has been revoked immediately.',
                'data' => $subscription,
            ], 200);
        }

        return response()->json([
            'success' => false,
            'message' => 'This subscription platform is not supported for cancellation.',
        ], 422);
    }

    /**
     * Undo a scheduled cancellation, so the subscription renews again.
     */
    public function resume(Subscription $subscription): JsonResponse
    {
        if (! $subscription->cancel_at_period_end || ! $subscription->isActive()) {
            return response()->json([
                'success' => false,
                'message' => 'Only an active subscription that is set to cancel can be resumed.',
            ], 422);
        }

        if ($subscription->platform !== 'stripe' || ! $subscription->provider_subscription_id) {
            return response()->json([
                'success' => false,
                'message' => 'App store subscriptions can only be resumed by the member in their store account.',
            ], 422);
        }

        try {
            $this->stripe->cancelSubscription($subscription->provider_subscription_id, false);
        } catch (ApiErrorException $e) {
            Log::warning('Admin could not resume a Stripe subscription.', ['subscription_id' => $subscription->id, 'error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Stripe could not resume this subscription right now. Please try again in a few minutes.',
            ], 422);
        }

        $subscription->update(['cancel_at_period_end' => false, 'canceled_at' => null, 'ends_at' => null]);

        $this->notifier->resumed($subscription, SubscriptionUpdateNotification::BY_ADMIN);

        return response()->json([
            'success' => true,
            'message' => 'Subscription resumed. It will renew as usual.',
            'data' => $subscription->fresh(),
        ], 200);
    }

    /**
     * Give a member a plan without payment, for example a guest professor or a reward. It unlocks
     * everything the plan does, until the date set or until an admin switches it off (cancel above).
     */
    public function grantComplimentary(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'plan_type' => ['required', Rule::in([PlanType::PREMIUM->value, PlanType::INDUSTRY->value])],
            'ends_at' => ['nullable', 'date', 'after:today', 'before:+5 years'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        if ($user->trashed() || $user->is_suspended || $user->hasRole('admin')) {
            return response()->json([
                'success' => false,
                'message' => 'Only an active member account can be given a plan.',
            ], 422);
        }

        $current = $user->subscriptions()->grantingAccess()->with('plan')->latest('id')->first();

        if ($current instanceof Subscription) {
            return response()->json([
                'success' => false,
                'message' => $current->isComplimentary()
                    ? 'This member already has a complimentary '.preg_replace('/\s+(monthly|yearly)$/i', '', (string) $current->plan?->name).' plan. Switch it off first to give a different one.'
                    : 'This member already pays for '.($current->plan?->name ?? 'a plan').'. A complimentary plan can only be given to a Basic member.',
            ], 422);
        }

        // Monthly and yearly plans of a type unlock the same features; the monthly one names it best.
        $plan = Plan::query()
            ->where('plan_type', $validated['plan_type'])
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->orderByRaw("CASE WHEN billing_cycle = 'monthly' THEN 0 ELSE 1 END")
            ->orderBy('sort_order')
            ->first();

        if (! $plan instanceof Plan) {
            return response()->json(['success' => false, 'message' => 'There is no plan of this type to give.'], 422);
        }

        // The date is the last day of access as the admin sees it: the end of that day in their time zone.
        $zone = $request->header('X-Timezone');
        $zone = is_string($zone) && in_array($zone, \DateTimeZone::listIdentifiers(), true) ? $zone : config('billing.display_timezone');
        $endsAt = isset($validated['ends_at'])
            ? Carbon::parse($validated['ends_at'], $zone)->endOfDay()->utc()
            : null;

        $subscription = Subscription::create([
            'user_id' => $user->id,
            'plan_id' => $plan->id,
            'platform' => Subscription::PLATFORM_COMPLIMENTARY,
            'status' => 'active',
            'current_period_start' => now(),
            'current_period_end' => $endsAt,
            'cancel_at_period_end' => false,
            'granted_by' => $request->user()->id,
            'grant_note' => $validated['note'] ?? null,
        ]);

        $this->notifier->complimentaryGranted($subscription->load('plan', 'user'));

        return response()->json([
            'success' => true,
            'message' => sprintf(
                '%s now has %s%s, free of charge.',
                trim($user->first_name.' '.$user->last_name) ?: $user->email,
                $validated['plan_type'] === PlanType::INDUSTRY->value ? 'Industry Pro' : 'Premium',
                $endsAt ? ' until '.$endsAt->copy()->setTimezone($zone)->format('j M Y') : '',
            ),
            'data' => $subscription->fresh(['plan']),
        ], 201);
    }

    private function daysLeft(Subscription $subscription): ?int
    {
        if (! $subscription->current_period_end) {
            return null;
        }

        $secondsLeft = $subscription->current_period_end->timestamp - now()->timestamp;

        return max(0, (int) ceil($secondsLeft / 86400));
    }
}
