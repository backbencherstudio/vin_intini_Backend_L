<?php

namespace App\Http\Controllers\Api;

use App\Enums\AdCampaignStatus;
use App\Enums\OtpType;
use App\Enums\PlanFeature;
use App\Enums\PlanType;
use App\Http\Controllers\Controller;
use App\Models\Otp;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\SubscriptionOtpNotification;
use App\Notifications\SubscriptionUpdateNotification;
use App\Services\Billing\RevenueCatService;
use App\Services\Billing\StripeService;
use App\Services\Billing\SubscriptionNotifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Subscription as StripeSubscription;

class SubscriptionController extends Controller
{
    private const MAX_OTP_ATTEMPTS = 5;

    /** Long enough for a slow inbox; wrong guesses are capped by MAX_OTP_ATTEMPTS. */
    private const OTP_VALID_MINUTES = 10;

    private const OTP_RESEND_SECONDS = 60;

    public function __construct(
        private readonly StripeService $stripe,
        private readonly RevenueCatService $revenueCat,
        private readonly SubscriptionNotifier $notifier,
    ) {}

    public function show(int $id): JsonResponse
    {
        $plan = Plan::where('status', 'active')->find($id);

        if (! $plan) {
            return response()->json([
                'success' => false,
                'message' => 'Plan not found.',
            ], 404);
        }

        $this->applyEffectivePricing($plan);
        $plan->setAttribute('checkout_type', $plan->isRevenueCat() ? 'revenuecat' : 'stripe');
        $plan->setAttribute('features', $this->featureList($plan->features ?? []));
        $plan->setAttribute('stripe_public_key', config('services.stripe.key'));

        return response()->json([
            'success' => true,
            'data' => [
                'stripe_public_key' => config('services.stripe.key'),
                'plan' => $plan,
            ],
        ], 200);
    }

    public function plans(Request $request): JsonResponse
    {
        $planType = $request->filled('plan_type')
            ? $request->string('plan_type')->trim()->lower()->toString()
            : ($request->filled('type') ? $request->string('type')->trim()->lower()->toString() : null);

        $plans = Plan::where('status', 'active')
            ->when($request->filled('billing_cycle'), fn ($query) => $query->where('billing_cycle', $request->string('billing_cycle')))
            ->when($planType, fn ($query) => $query->where('plan_type', $planType))
            ->where(function ($query): void {
                $query->whereNotNull('stripe_price_id')
                    ->orWhereNotNull('revenuecat_store_identifier_ios')
                    ->orWhereNotNull('revenuecat_store_identifier_android');
            })
            ->orderBy('sort_order')
            ->orderBy('billing_rate')
            ->get(['id', 'name', 'short_description', 'billing_cycle', 'plan_type', 'billing_rate', 'discount_percent', 'discount_duration', 'badge_color', 'features', 'stripe_price_id', 'revenuecat_store_identifier_ios', 'revenuecat_store_identifier_android']);

        $plans->each(function (Plan $plan): void {
            $this->applyEffectivePricing($plan);
            $plan->setAttribute('checkout_type', $plan->isRevenueCat() ? 'revenuecat' : 'stripe');
            $plan->setAttribute('features', $this->featureList($plan->features ?? []));
        });

        return response()->json([
            'success' => true,
            'data' => [
                'stripe_public_key' => config('services.stripe.key'),
                'plans' => $plans,
            ],
        ], 200);
    }

    public function sendOtp(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
            'checkout_type' => ['required', 'string', 'in:stripe,revenuecat'],
            // The member asked for a new code; otherwise a code that is still valid is reused.
            'resend' => ['sometimes', 'boolean'],
        ]);

        $plan = Plan::findOrFail($validated['plan_id']);

        if ($validated['checkout_type'] === 'revenuecat') {
            return response()->json([
                'success' => false,
                'message' => 'This plan is purchased in the app store via RevenueCat. Complete the purchase in the app and your subscription will activate automatically.',
            ], 422);
        }

        if (! $plan->stripe_price_id) {
            return response()->json([
                'success' => false,
                'message' => 'This plan is not configured for Stripe payments.',
            ], 422);
        }

        $user = $request->user();

        if (($blocked = $this->checkoutBlockedResponse($user)) instanceof JsonResponse) {
            return $blocked;
        }

        return $this->sendOtpToUser($user, (bool) ($validated['resend'] ?? false));
    }

    public function create(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'plan_id' => ['required', 'integer', 'exists:plans,id'],
            'otp' => ['required', 'digits:4'],
            'payment_method' => ['required', 'string'],
            'checkout_type' => ['required', 'string', 'in:stripe,revenuecat'],
        ]);

        $user = $request->user();

        $plan = Plan::findOrFail($validated['plan_id']);

        if ($validated['checkout_type'] === 'revenuecat') {
            return response()->json([
                'success' => false,
                'message' => 'This plan is purchased in the app store via RevenueCat. Complete the purchase in the app and your subscription will activate automatically.',
            ], 422);
        }

        if ($plan->status !== 'active') {
            return response()->json([
                'success' => false,
                'message' => 'This plan is not available for subscription.',
            ], 422);
        }

        if (! $plan->stripe_price_id) {
            return response()->json([
                'success' => false,
                'message' => 'This plan is not configured for Stripe payments.',
            ], 422);
        }

        // One checkout at a time per member: two quick taps must not create two paid subscriptions.
        $lock = Cache::lock('subscription-create:'.$user->id, 60);

        if (! $lock->get()) {
            return response()->json([
                'success' => false,
                'message' => 'Your payment is already being processed. Please wait a moment.',
            ], 429);
        }

        try {
            if (($blocked = $this->checkoutBlockedResponse($user)) instanceof JsonResponse) {
                return $blocked;
            }

            if (! $this->verifyOtp($user, $validated['otp'])) {
                return $this->invalidOtpResponse($user);
            }

            return $this->completeSubscription($user, $plan, $validated['payment_method']);
        } finally {
            $lock->release();
        }
    }

    public function status(Request $request): JsonResponse
    {
        $user = $request->user();

        $subscription = $user->activeSubscription()
            ?? Subscription::with('plan')
                ->where('user_id', $user->id)
                ->latest()
                ->first();

        if ($subscription) {
            $wasAwaitingPayment = $subscription->status === 'incomplete';
            $this->stripe->hydrateSubscriptionDates($subscription);

            // A 3D Secure payment finished: this is when the subscription really started.
            if ($wasAwaitingPayment && $subscription->isActive()) {
                $this->notifier->started($subscription);
            }
        }

        if (! $subscription || ! $subscription->grantsAccess()) {
            // The grace days of a failed renewal are over: the plan is paused, and a new card (or, for
            // a store subscription, a fixed payment method in the store) brings it back.
            $isPausedForPayment = $subscription instanceof Subscription
                && (($subscription->platform === 'stripe' && $subscription->provider_subscription_id && in_array($subscription->status, ['past_due', 'unpaid'], true))
                    || ($subscription->isStoreBilled() && $subscription->status === 'past_due' && ! $subscription->cancel_at_period_end));

            return response()->json([
                'success' => true,
                'data' => [
                    'isActive' => false,
                    'plan' => null,
                    'expiresAt' => null,
                    'willRenew' => false,
                    'paymentIssue' => $isPausedForPayment ? [
                        'subscription_id' => $subscription->id,
                        'plan' => $subscription->plan?->name,
                        'amount' => $subscription->plan?->billing_rate,
                        'platform' => $subscription->platform,
                        'store' => $subscription->store,
                        'manageUrl' => $subscription->storeManagementUrl(),
                    ] : null,
                ],
            ], 200);
        }

        $plan = $subscription->plan;

        return response()->json([
            'success' => true,
            'data' => [
                'isActive' => true,
                'id' => $subscription->id,
                'subscription_id' => $subscription->id,
                'plan' => $plan ? [
                    'id' => $plan->id,
                    'name' => $plan->name,
                    'features' => $plan->features,
                    'billing_cycle' => $plan->billing_cycle,
                    'billing_rate' => $plan->billing_rate,
                ] : null,
                'expiresAt' => $subscription->current_period_end?->toIso8601String(),
                'willRenew' => ! $subscription->cancel_at_period_end && ! $subscription->isComplimentary(),
                // Store subscriptions are managed in the App Store / Google Play, not on the web.
                'platform' => $subscription->platform,
                'store' => $subscription->store,
                // The App Store / Google Play page where a store subscription is managed.
                'manageUrl' => $subscription->storeManagementUrl(),
                'status' => $subscription->status,
                // Given by an admin without payment: nothing to cancel or renew.
                'isComplimentary' => $subscription->isComplimentary(),
                // A renewal failed: access lasts until then unless the card is fixed.
                'accessUntil' => $subscription->graceEndsAt()?->toIso8601String(),
            ],
        ], 200);
    }

    /**
     * Undo a cancellation that has not taken effect yet: the subscription renews as before.
     */
    public function resume(Request $request, Subscription $subscription): JsonResponse
    {
        if ($subscription->user_id !== $request->user()->id) {
            return response()->json(['success' => false, 'message' => 'This subscription does not belong to you.'], 403);
        }

        if (! $subscription->cancel_at_period_end || ! $subscription->isActive()) {
            return response()->json(['success' => false, 'message' => 'This subscription is not scheduled to end.'], 422);
        }

        // App Store and Google Play subscriptions are resumed in the store, not by us.
        if ($subscription->platform !== 'stripe' || ! $subscription->provider_subscription_id) {
            return response()->json([
                'success' => false,
                'message' => 'Turn auto-renew back on from the App Store or Google Play subscription settings.',
            ], 422);
        }

        $storeSubscription = $request->user()->billingStoreSubscription();

        if ($storeSubscription instanceof Subscription) {
            return response()->json([
                'success' => false,
                'message' => "Your plan now continues through {$storeSubscription->storeName()}. Turning this subscription back on would bill you twice.",
                'data' => ['reason' => 'store_subscription', 'manageUrl' => $storeSubscription->storeManagementUrl()],
            ], 422);
        }

        try {
            $this->stripe->cancelSubscription($subscription->provider_subscription_id, false);
        } catch (ApiErrorException $e) {
            Log::warning('Stripe subscription resume failed.', ['subscription_id' => $subscription->id, 'error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'We could not resume your subscription right now. Please try again in a few minutes.',
            ], 422);
        }

        $subscription->update(['cancel_at_period_end' => false, 'canceled_at' => null, 'ends_at' => null]);

        $this->notifier->resumed($subscription, SubscriptionUpdateNotification::BY_MEMBER);

        return response()->json([
            'success' => true,
            'message' => 'Your subscription will renew as usual.',
            'data' => ['subscription' => ['id' => $subscription->id, 'status' => $subscription->status, 'cancel_at_period_end' => false]],
        ], 200);
    }

    public function cancel(Request $request, Subscription $subscription): JsonResponse
    {
        $user = $request->user();

        if ($subscription->user_id !== $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'This subscription does not belong to you.',
            ], 403);
        }

        if ($subscription->status === 'canceled') {
            return response()->json([
                'success' => false,
                'message' => 'This subscription is already canceled.',
            ], 422);
        }

        if ($subscription->platform === 'stripe') {
            if (! $subscription->provider_subscription_id) {
                return response()->json([
                    'success' => false,
                    'message' => 'This subscription cannot be canceled from here.',
                ], 422);
            }

            // A renewal is unpaid: "cancel at period end" would keep retrying the card for a period the
            // member no longer has. End it now and drop the unpaid invoice instead.
            if (in_array($subscription->status, ['past_due', 'unpaid'], true)) {
                return $this->cancelUnpaidSubscription($subscription);
            }

            try {
                $this->stripe->cancelSubscription($subscription->provider_subscription_id, true);
            } catch (ApiErrorException $e) {
                Log::warning('Stripe subscription cancel failed.', ['subscription_id' => $subscription->id, 'error' => $e->getMessage()]);

                return response()->json([
                    'success' => false,
                    'message' => 'We could not cancel your subscription right now. Please try again in a few minutes.',
                ], 422);
            }

            $subscription->update([
                'cancel_at_period_end' => true,
                'canceled_at' => now(),
                'ends_at' => $subscription->current_period_end,
            ]);

            $this->notifier->cancellationScheduled($subscription, SubscriptionUpdateNotification::BY_MEMBER);

            return response()->json([
                'success' => true,
                'message' => 'Subscription will be canceled at the end of the current billing period.',
                'data' => [
                    'subscription' => [
                        'id' => $subscription->id,
                        'status' => $subscription->status,
                        'cancel_at_period_end' => true,
                    ],
                ],
            ], 200);
        }

        if ($subscription->isComplimentary()) {
            return response()->json([
                'success' => false,
                'message' => 'This plan was given to you by Mind Unite at no charge, so there is nothing to cancel. Contact support if you no longer want it.',
            ], 422);
        }

        if ($subscription->platform !== 'revenuecat') {
            return response()->json([
                'success' => false,
                'message' => 'This subscription platform is not supported for cancellation.',
            ], 422);
        }

        // Apple and Google bill store subscriptions; only the member can stop that, in the store.
        // Taking access away here would leave them paying for nothing.
        $store = strtoupper((string) $subscription->store) === 'PLAY_STORE' ? 'Google Play' : 'App Store';

        return response()->json([
            'success' => false,
            'message' => "This subscription is billed by the {$store}. Cancel it in your {$store} subscription settings; you keep your benefits until the end of the period you paid for.",
        ], 422);
    }

    public function billingHistory(Request $request): JsonResponse
    {
        $user = $request->user();

        $perPage = min(max($request->integer('per_page', 10), 1), 100);
        $type = $request->string('type')->trim()->lower()->toString();

        $query = Transaction::query()->where('user_id', $user->id);

        if ($type === 'boosting') {
            $query->whereNotNull('ad_campaign_id')
                ->with([
                    'adCampaign.boostPackage',
                    'adCampaign.boostable',
                ]);
        } elseif ($type === 'all') {
            $query->with([
                'plan',
                'subscription',
                'adCampaign.boostPackage',
                'adCampaign.boostable',
            ]);
        } else {
            // Default: 'subscription'
            $query->whereNull('ad_campaign_id')
                ->with(['plan', 'subscription']);
        }

        $paginated = $query->latest('id')->paginate($perPage);

        $transactions = $paginated->getCollection()->map(function (Transaction $transaction): array {
            $formattedBrand = match (strtolower((string) $transaction->card_brand)) {
                'visa' => 'VISA',
                'mastercard' => 'Mastercard',
                'amex', 'american_express', 'american express' => 'AMEX',
                'discover' => 'Discover',
                'jcb' => 'JCB',
                'diners', 'diners_club', 'diners club' => 'Diners Club',
                default => ! empty($transaction->card_brand) ? ucfirst((string) $transaction->card_brand) : null,
            };

            $cardLast4 = $transaction->card_last4;
            $platform = $transaction->paymentPlatform();
            if ($platform !== 'stripe') {
                // Apple and Google take the payment: we never see the card.
                $paymentMethod = $platform === 'play_store' ? 'Google Play' : 'App Store';
            } elseif ($formattedBrand && $cardLast4) {
                $paymentMethod = "{$formattedBrand} ****{$cardLast4}";
            } elseif ($formattedBrand) {
                $paymentMethod = $formattedBrand;
            } elseif ($cardLast4) {
                $paymentMethod = "Card ****{$cardLast4}";
            } else {
                $paymentMethod = 'Credit/Debit Card';
            }

            $statusLower = strtolower((string) $transaction->status);
            $statusLabel = match ($statusLower) {
                'succeeded', 'paid' => 'Paid',
                'expired' => 'Expired',
                'failed' => 'Failed',
                'refunded' => 'Refunded',
                'partially_refunded' => 'Partially refunded',
                'pending' => 'Pending',
                'canceled', 'cancelled' => 'Cancelled',
                default => ucfirst((string) $transaction->status),
            };

            $amount = (float) $transaction->amount;
            $currency = strtolower((string) ($transaction->currency ?? 'usd'));
            $currencySymbol = match ($currency) {
                'usd' => '$',
                'eur' => '€',
                'gbp' => '£',
                default => strtoupper($currency).' ',
            };

            $issueDate = $transaction->paid_at ?? $transaction->created_at;

            // Boosting transaction representation (customized for Boosting Tab)
            if ($transaction->ad_campaign_id !== null) {
                $campaign = $transaction->adCampaign;
                $durationDays = (int) ($campaign?->duration_days ?? 0);
                $durationFormatted = $durationDays === 1 ? '1 day' : "{$durationDays} days";
                $amountFormattedOnly = $currencySymbol.number_format($amount, 2);
                $amountDurationFormatted = $durationDays > 0
                    ? "{$amountFormattedOnly} / {$durationFormatted}"
                    : $amountFormattedOnly;

                $package = $campaign?->boostPackage;
                $boostable = $campaign?->boostable;

                $campaignStatus = $campaign?->status instanceof AdCampaignStatus
                    ? $campaign->status->value
                    : (string) ($campaign?->status ?? 'active');

                $packageName = $package?->name ?? ($durationDays > 0 ? "Custom ({$durationDays} Days)" : 'Custom Boost');

                return [
                    'id' => $transaction->id,
                    'type' => 'boosting',
                    'invoice_no' => $transaction->invoiceNumber(),
                    'transaction_id' => $transaction->provider_transaction_id,
                    'status' => $statusLabel,
                    'payment_status' => $transaction->status,
                    'payment_date' => $issueDate?->toIso8601String(),
                    'payment_date_formatted' => $issueDate?->format('d M Y h:i A'),
                    'payment_method' => $paymentMethod,
                    'payment_platform' => $platform,
                    'refunded_amount' => (float) $transaction->refunded_amount,
                    'has_receipt' => $this->hasReceipt($transaction, $platform),
                    'card_brand' => $transaction->card_brand,
                    'card_last4' => $transaction->card_last4,
                    'amount' => $amount,
                    'currency' => $currency,
                    'duration_days' => $durationDays,
                    'amount_formatted' => $amountFormattedOnly,
                    'duration_formatted' => $durationFormatted,
                    'amount_duration_formatted' => $amountDurationFormatted,
                    'package_name' => $packageName,
                    'product_id' => $boostable?->product_id,
                    'package' => [
                        'id' => $package?->id,
                        'name' => $packageName,
                        'duration_days' => $durationDays,
                        'is_custom' => $campaign?->isCustom() ?? ($package === null),
                    ],
                    'product' => $boostable ? [
                        'id' => $boostable->id,
                        'product_id' => $boostable->product_id ?? null,
                        'name' => $boostable->product_name ?? $boostable->name ?? null,
                        'product_name' => $boostable->product_name ?? $boostable->name ?? null,
                        'slug' => $boostable->slug ?? null,
                        'image' => $boostable->image_url ?? $boostable->image ?? null,
                    ] : null,
                    'boost_period' => [
                        'starts_at' => $campaign?->starts_at?->toIso8601String(),
                        'ends_at' => $campaign?->ends_at?->toIso8601String(),
                        'campaign_status' => $campaignStatus,
                    ],
                ];
            }

            $cycle = strtolower((string) ($transaction->plan?->billing_cycle ?? 'monthly'));

            // The period this payment paid for, as Stripe billed it. Older rows predate the stored
            // period, so estimate it from the payment date and the plan's cycle.
            $periodStart = $transaction->period_start ?? $issueDate;
            $periodEnd = $transaction->period_end ?? match ($cycle) {
                'yearly' => $issueDate?->copy()->addYear(),
                'weekly' => $issueDate?->copy()->addWeek(),
                default => $issueDate?->copy()->addMonth(),
            };

            // An invoice is for one amount: the plan's cycle belongs in the plan column.
            $amountFormatted = $currencySymbol.number_format($amount, 2);

            $planType = $transaction->plan?->plan_type instanceof PlanType
                ? $transaction->plan->plan_type->value
                : ($transaction->plan?->plan_type ?? 'premium');

            return [
                'id' => $transaction->id,
                'invoice_no' => $transaction->invoiceNumber(),
                'transaction_id' => $transaction->provider_transaction_id,
                'status' => $statusLabel,
                'payment_status' => $transaction->status,
                'plan' => $transaction->plan ? [
                    'id' => $transaction->plan->id,
                    'name' => $transaction->plan->name,
                    'plan_type' => $planType,
                    'billing_cycle' => $transaction->plan->billing_cycle,
                    'billing_rate' => (float) $transaction->plan->billing_rate,
                    'badge_color' => $transaction->plan->badge_color,
                ] : null,
                'issue_date' => $issueDate?->toIso8601String(),
                'due_date' => $periodEnd?->toIso8601String(),
                'period_start' => $periodStart?->toIso8601String(),
                'period_end' => $periodEnd?->toIso8601String(),
                'payment_platform' => $platform,
                'refunded_amount' => (float) $transaction->refunded_amount,
                'has_receipt' => $this->hasReceipt($transaction, $platform),
                'payment_method' => $paymentMethod,
                'card_brand' => $transaction->card_brand,
                'card_last4' => $transaction->card_last4,
                'amount' => $amount,
                'currency' => $currency,
                'amount_formatted' => $amountFormatted,
                'receipt_url' => null,
            ];
        })->values();

        return response()->json([
            'success' => true,
            'message' => 'Billing history retrieved successfully.',
            'data' => $transactions,
            'pagination' => [
                'current_page' => $paginated->currentPage(),
                'last_page' => $paginated->lastPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
            ],
        ], 200);
    }

    /**
     * The member's receipt for one payment. Stripe hosts it; the link is fetched fresh each time.
     */
    public function receipt(Request $request, Transaction $transaction): JsonResponse
    {
        if ($transaction->user_id !== $request->user()->id) {
            return response()->json(['success' => false, 'message' => 'Receipt not found.'], 404);
        }

        $platform = $transaction->paymentPlatform();

        if ($platform !== 'stripe') {
            $store = $platform === 'play_store' ? 'Google Play' : 'Apple';

            return response()->json([
                'success' => false,
                'message' => "This purchase was made through {$store}. Your receipt is in your {$store} account.",
            ], 422);
        }

        if (! $this->hasReceipt($transaction, $platform)) {
            return response()->json(['success' => false, 'message' => 'A receipt is only available for completed payments.'], 422);
        }

        try {
            $url = $this->stripe->receiptUrl((string) $transaction->provider_transaction_id, $transaction->provider_invoice_id);
        } catch (ApiErrorException $e) {
            Log::warning('Receipt lookup failed.', ['transaction_id' => $transaction->id, 'error' => $e->getMessage()]);
            $url = null;
        }

        if (! $url) {
            return response()->json(['success' => false, 'message' => 'We could not load this receipt right now. Please try again later.'], 422);
        }

        return response()->json(['success' => true, 'data' => ['url' => $url]], 200);
    }

    private function hasReceipt(Transaction $transaction, string $platform): bool
    {
        $id = (string) $transaction->provider_transaction_id;

        return $platform === 'stripe'
            && in_array($transaction->status, Transaction::SUCCESSFUL_STATUSES, true)
            && (str_starts_with($id, 'pi_') || str_starts_with($id, 'inv_') || $transaction->provider_invoice_id !== null);
    }

    private function applyEffectivePricing(Plan $plan): void
    {
        $hasActiveDiscount = $plan->hasActiveDiscount();
        $originalRate = number_format((float) $plan->billing_rate, 2, '.', '');
        $effectiveRate = $plan->effectiveBillingRate();

        $plan->setAttribute('original_billing_rate', $originalRate);
        $plan->setAttribute('has_active_discount', $hasActiveDiscount);
        $plan->setAttribute('billing_rate', $effectiveRate);
        $plan->setAttribute('discount_percent', $hasActiveDiscount ? $plan->discount_percent : 0);
    }

    private function featureList(array $features): array
    {
        $labels = PlanFeature::labels();

        $list = [];
        foreach ($labels as $slug => $label) {
            $list[] = ['key' => $label, 'value' => in_array($slug, $features, true)];
        }

        foreach ($features as $slug) {
            if (! isset($labels[$slug])) {
                $list[] = ['key' => str_replace('_', ' ', ucwords($slug, '_')), 'value' => true];
            }
        }

        return $list;
    }

    /**
     * A member who goes back to try another card keeps the code already in their inbox, so they
     * are never stuck waiting; a new code is sent on request, at most once a minute.
     */
    private function sendOtpToUser(User $user, bool $resend = false): JsonResponse
    {
        $otpRecord = Otp::where('user_id', $user->id)
            ->where('type', OtpType::SUBSCRIPTION->value)
            ->first();

        $isStillValid = $otpRecord && $otpRecord->expires_at->greaterThan(now());

        if ($isStillValid && ! $resend) {
            return response()->json([
                'success' => true,
                'message' => 'Use the code we already sent to your email.',
                'data' => [
                    'email' => $user->email,
                    'requires_verification' => true,
                    'already_sent' => true,
                    'resend_available_in' => $this->secondsUntilResend($otpRecord),
                ],
            ], 200);
        }

        if ($isStillValid && ($wait = $this->secondsUntilResend($otpRecord)) > 0) {
            return response()->json([
                'success' => false,
                'message' => "Please wait {$wait} seconds before requesting a new code.",
                'data' => ['resend_available_in' => $wait],
            ], 429);
        }

        $otp = random_int(1000, 9999);

        Cache::forget($this->otpAttemptsKey($user));

        Otp::updateOrCreate(
            ['user_id' => $user->id, 'type' => OtpType::SUBSCRIPTION->value],
            ['otp' => $otp, 'expires_at' => now()->addMinutes(self::OTP_VALID_MINUTES), 'verified_at' => null],
        );

        $user->notify(new SubscriptionOtpNotification($otp));

        $data = [
            'email' => $user->email,
            'requires_verification' => true,
            'already_sent' => false,
            'resend_available_in' => self::OTP_RESEND_SECONDS,
        ];

        if (app()->environment('local')) {
            $data['debug_otp'] = (string) $otp;
        }

        return response()->json([
            'success' => true,
            'message' => 'OTP sent to your email. Submit the request again with the OTP and payment method to complete the subscription.',
            'data' => $data,
        ], 200);
    }

    /**
     * A paid plan that is still live blocks buying another. A complimentary plan from an admin does
     * not: the member may start paying, and the paid plan then replaces it.
     */
    /**
     * Why the member cannot start a web subscription now, or null when they can. An App Store or
     * Google Play subscription that still bills them comes first: we cannot stop it, so a web
     * plan next to it would charge them twice.
     */
    private function checkoutBlockedResponse(User $user): ?JsonResponse
    {
        $storeSubscription = $user->billingStoreSubscription();

        if ($storeSubscription instanceof Subscription) {
            return $this->storeSubscriptionResponse($storeSubscription);
        }

        return $this->hasActiveSubscription($user) ? $this->alreadySubscribedResponse($user) : null;
    }

    private function storeSubscriptionResponse(Subscription $storeSubscription): JsonResponse
    {
        $store = (string) $storeSubscription->storeName();
        $storeTitle = ucfirst($store);
        // "App Store" / "Google Play", for "your App Store subscription settings".
        $storeAccount = $storeSubscription->isPlayStore() ? 'Google Play' : 'App Store';
        $plan = $storeSubscription->plan?->name ?? 'your plan';
        $endsOn = ($storeSubscription->ends_at ?? $storeSubscription->current_period_end)?->copy()
            ->setTimezone(config('billing.display_timezone', 'America/New_York'))
            ->format('M j, Y');

        [$message, $reason] = match (true) {
            $storeSubscription->status === 'past_due' => [
                "Your last {$plan} renewal in {$store} didn't go through, and {$store} is still trying to collect it. Update your payment method in {$store} to keep your plan. To pay on the website instead, cancel the subscription in {$store} first so you are not charged twice.",
                'store_payment_failed',
            ],
            $storeSubscription->cancel_at_period_end => [
                "Your {$plan} plan from {$store} is active until ".($endsOn ?? 'the end of its period')." and won't renew. You can subscribe here once it ends.",
                'store_subscription_ending',
            ],
            default => [
                "You already have {$plan} through {$store}. {$storeTitle} bills it, so you can manage or change it in your {$storeAccount} subscription settings.",
                'store_subscription',
            ],
        };

        return response()->json([
            'success' => false,
            'message' => $message,
            'data' => [
                'reason' => $reason,
                'store' => $storeSubscription->store,
                'manageUrl' => $storeSubscription->storeManagementUrl(),
            ],
        ], 422);
    }

    /** A member on a failed renewal is told to fix the card instead of buying a second plan. */
    private function alreadySubscribedResponse(User $user): JsonResponse
    {
        $isRetrying = $user->subscriptions()
            ->grantingAccess()
            ->whereIn('status', ['past_due', 'unpaid'])
            ->exists();

        return response()->json([
            'success' => false,
            'message' => $isRetrying
                ? "Your last renewal payment didn't go through. Update your card on the Billing page to keep your plan."
                : 'You already have an active subscription.',
            'data' => ['reason' => $isRetrying ? 'payment_failed' : 'already_subscribed'],
        ], 422);
    }

    private function hasActiveSubscription(User $user): bool
    {
        return $user->subscriptions()
            ->grantingAccess()
            ->where('platform', '!=', Subscription::PLATFORM_COMPLIMENTARY)
            ->exists();
    }

    private function verifyOtp(User $user, string $otp): bool
    {
        $otpRecord = Otp::where('user_id', $user->id)
            ->where('type', OtpType::SUBSCRIPTION->value)
            ->first();

        if (! $otpRecord || (string) $otpRecord->otp !== $otp) {
            return false;
        }

        return $otpRecord->expires_at && ! now()->greaterThan($otpRecord->expires_at);
    }

    private function secondsUntilResend(Otp $otpRecord): int
    {
        $issuedAt = $otpRecord->updated_at ?? $otpRecord->created_at;

        return $issuedAt
            ? max(0, self::OTP_RESEND_SECONDS - (int) $issuedAt->diffInSeconds(now()))
            : 0;
    }

    private function otpAttemptsKey(User $user): string
    {
        return 'subscription-otp-attempts:'.$user->id;
    }

    private function invalidOtpResponse(User $user): JsonResponse
    {
        $otpRecord = Otp::where('user_id', $user->id)
            ->where('type', OtpType::SUBSCRIPTION->value)
            ->first();
        $expired = $otpRecord && $otpRecord->expires_at && now()->greaterThan($otpRecord->expires_at);

        // A 4-digit code can be guessed by brute force: after a few wrong tries the code is void.
        if ($otpRecord && ! $expired) {
            $key = $this->otpAttemptsKey($user);
            Cache::add($key, 0, now()->addMinutes(10));

            if (Cache::increment($key) >= self::MAX_OTP_ATTEMPTS) {
                $otpRecord->delete();
                Cache::forget($key);

                return response()->json([
                    'success' => false,
                    'message' => 'Too many incorrect codes. Please request a new code.',
                    'data' => ['can_resend_otp' => true],
                ], 429);
            }
        }

        return response()->json([
            'success' => false,
            'message' => $expired ? 'OTP expired. Please request a new one.' : 'Invalid OTP.',
            'data' => ['can_resend_otp' => $expired],
        ], 400);
    }

    private function completeSubscription(User $user, Plan $plan, string $paymentMethodId): JsonResponse
    {
        try {
            // Outside the DB transaction: the Stripe customer exists even if a later step fails,
            // so keeping its id on the user stops every failed attempt from creating a new customer.
            $customer = $this->stripe->getOrCreateCustomer($user);

            // A renewal that failed and its grace days ran out (so the member has no access, and got
            // this far): end it, or it would keep retrying the old card next to the new plan.
            $endedIds = $this->stripe->endUnpaidSubscriptions($customer->id);

            if ($endedIds !== []) {
                Subscription::where('platform', 'stripe')
                    ->whereIn('provider_subscription_id', $endedIds)
                    ->update(['status' => 'canceled', 'cancel_at_period_end' => false, 'canceled_at' => now(), 'ends_at' => now()]);
            }

            // Our records can lag behind Stripe (a missed webhook). Stripe is the source of truth.
            if ($this->stripe->liveSubscriptionIds($customer->id) !== []) {
                return response()->json([
                    'success' => false,
                    'message' => 'You already have an active subscription.',
                ], 422);
            }

            DB::beginTransaction();

            $this->stripe->attachPaymentMethod($paymentMethodId, $customer->id);

            $stripeSubscription = $this->stripe->createSubscription(
                $plan,
                $customer->id,
                $user->id,
                $paymentMethodId,
            );

            $paymentIntent = $this->paymentIntentFrom($stripeSubscription);
            $clientSecret = $paymentIntent?->client_secret
                ?? data_get($stripeSubscription, 'latest_invoice.confirmation_secret.client_secret');
            $paymentStatus = $paymentIntent?->status ?? 'requires_action';

            if ($stripeSubscription->status === 'incomplete' && $clientSecret && $paymentStatus === 'requires_action') {
                $this->storeSubscriptionRecord($stripeSubscription, $plan, $user, $customer->id, $paymentIntent);

                DB::commit();
                Otp::where('user_id', $user->id)->where('type', OtpType::SUBSCRIPTION->value)->delete();

                return response()->json([
                    'success' => true,
                    'message' => 'Additional authentication is required to complete your payment.',
                    'data' => [
                        'requires_action' => true,
                        'payment_intent_client_secret' => $clientSecret,
                        'payment_status' => $paymentStatus,
                    ],
                ], 200);
            }

            if (! in_array($stripeSubscription->status, ['active', 'trialing'])) {
                $declineReason = data_get($paymentIntent, 'last_payment_error.message');

                // A declined card leaves an unpaid subscription behind in Stripe: end it now.
                DB::rollBack();
                $this->discardIncompleteSubscription($stripeSubscription->id);

                if ($declineReason) {
                    return response()->json([
                        'success' => false,
                        'message' => $declineReason,
                        'errors' => ['error' => $declineReason],
                        'data' => ['reason' => 'card_declined'],
                    ], 422);
                }

                throw new InvalidRequestException("Subscription could not be activated (status: {$stripeSubscription->status}).");
            }

            $subscription = $this->storeSubscriptionRecord($stripeSubscription, $plan, $user, $customer->id, $paymentIntent);

            DB::commit();
            Otp::where('user_id', $user->id)->where('type', OtpType::SUBSCRIPTION->value)->delete();

            $this->notifier->started(
                $subscription,
                $paymentIntent?->id ? Transaction::where('provider_transaction_id', $paymentIntent->id)->first() : null,
            );

            return response()->json([
                'success' => true,
                'message' => 'Subscription activated successfully.',
                'data' => [
                    'subscription' => [
                        'id' => $subscription->id,
                        'provider_subscription_id' => $subscription->provider_subscription_id,
                        'status' => $subscription->status,
                        'plan' => [
                            'id' => $plan->id,
                            'name' => $plan->name,
                            'billing_cycle' => $plan->billing_cycle,
                            'billing_rate' => $plan->billing_rate,
                        ],
                        'expires_at' => $subscription->current_period_end?->toIso8601String(),
                    ],
                ],
            ], 201);
        } catch (CardException $exception) {
            $this->rollBackOpenTransaction();

            // Card errors are written for the cardholder ("Your card was declined."), so they are safe to
            // show. The code stays valid: the member can go back and pay with another card.
            $reason = $exception->getMessage() ?: 'Your card was declined.';

            return response()->json([
                'success' => false,
                'message' => $reason,
                'errors' => ['error' => $reason],
                'data' => ['reason' => 'card_declined'],
            ], 422);
        } catch (ApiErrorException $exception) {
            $this->rollBackOpenTransaction();
            Log::warning('Stripe subscription checkout failed.', ['user_id' => $user->id, 'plan_id' => $plan->id, 'error' => $exception->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'We could not complete the payment with this card. Please try a different card.',
                'errors' => ['error' => 'We could not complete the payment with this card. Please try another card.'],
                'data' => ['reason' => 'card_declined'],
            ], 422);
        } catch (\Throwable $exception) {
            $this->rollBackOpenTransaction();
            report($exception);

            return response()->json([
                'success' => false,
                'message' => 'Subscription failed. Please try again.',
            ], 500);
        }
    }

    private function cancelUnpaidSubscription(Subscription $subscription): JsonResponse
    {
        $previous = $subscription->only(['status', 'cancel_at_period_end', 'canceled_at', 'ends_at']);

        // Ended in our records first, so the customer.subscription.deleted webhook has nothing new to announce.
        $subscription->update(['status' => 'canceled', 'cancel_at_period_end' => false, 'canceled_at' => now(), 'ends_at' => now()]);

        try {
            $this->stripe->endUnpaidSubscription((string) $subscription->provider_subscription_id);
        } catch (ApiErrorException $e) {
            $subscription->update($previous);
            Log::warning('Stripe unpaid subscription cancel failed.', ['subscription_id' => $subscription->id, 'error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'We could not cancel your subscription right now. Please try again in a few minutes.',
            ], 422);
        }

        $this->notifier->ended($subscription, SubscriptionUpdateNotification::ENDED_BY_MEMBER_UNPAID);

        return response()->json([
            'success' => true,
            'message' => "Your subscription has been canceled. Your last payment didn't go through, so it ended now and you won't be charged.",
            'data' => [
                'subscription' => [
                    'id' => $subscription->id,
                    'status' => 'canceled',
                    'cancel_at_period_end' => false,
                ],
            ],
        ], 200);
    }

    private function discardIncompleteSubscription(string $stripeSubscriptionId): void
    {
        try {
            $this->stripe->cancelSubscriptionNow($stripeSubscriptionId);
        } catch (ApiErrorException $e) {
            // Stripe expires an unpaid first invoice after a day anyway.
            Log::info('Could not cancel an incomplete Stripe subscription.', ['subscription' => $stripeSubscriptionId, 'error' => $e->getMessage()]);
        }
    }

    private function rollBackOpenTransaction(): void
    {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
    }

    /**
     * The PaymentIntent of the subscription's first invoice: inline on old Stripe API versions,
     * listed under the invoice's payments since 2025-03-31.
     */
    private function paymentIntentFrom(StripeSubscription $stripeSubscription): ?object
    {
        $paymentIntent = data_get($stripeSubscription, 'latest_invoice.payment_intent');

        if (is_object($paymentIntent) && isset($paymentIntent->id)) {
            return $paymentIntent;
        }

        $paymentIntentId = data_get($stripeSubscription, 'latest_invoice.payments.data.0.payment.payment_intent');

        if (is_object($paymentIntentId)) {
            return $paymentIntentId;
        }

        if (! is_string($paymentIntentId) || $paymentIntentId === '') {
            return null;
        }

        try {
            return $this->stripe->retrievePaymentIntent($paymentIntentId);
        } catch (ApiErrorException) {
            return null;
        }
    }

    private function storeSubscriptionRecord(
        StripeSubscription $stripeSubscription,
        Plan $plan,
        User $user,
        string $customerId,
        ?object $paymentIntent = null,
    ): Subscription {
        [$periodStart, $periodEnd] = $this->stripe->periodDatesFromSubscription($stripeSubscription);

        $priceId = data_get($stripeSubscription, 'items.data.0.price.id') ?? $plan->stripe_price_id;
        $productId = data_get($stripeSubscription, 'items.data.0.price.product') ?? $plan->stripe_product_id;

        $subscription = Subscription::updateOrCreate(
            [
                'provider_subscription_id' => $stripeSubscription->id,
                'platform' => 'stripe',
            ],
            [
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'provider_customer_id' => $customerId,
                'product_id' => $productId,
                'price_id' => $priceId,
                'status' => $stripeSubscription->status ?? 'active',
                'current_period_start' => $periodStart,
                'current_period_end' => $periodEnd,
                'cancel_at_period_end' => (bool) $stripeSubscription->cancel_at_period_end,
                'canceled_at' => null,
                'ends_at' => null,
            ],
        );

        $latestInvoice = $stripeSubscription->latest_invoice ?? null;
        $invoiceId = is_string($latestInvoice) ? $latestInvoice : data_get($latestInvoice, 'id');

        $this->storeTransactionRecord($paymentIntent, $subscription, $user, $plan, $invoiceId);

        return $subscription;
    }

    private function storeTransactionRecord(
        ?object $paymentIntent,
        Subscription $subscription,
        User $user,
        Plan $plan,
        ?string $invoiceId = null,
    ): void {
        if (! $paymentIntent?->id) {
            return;
        }

        // The invoice.paid webhook may record this payment at the same moment: see recordForProvider.
        Transaction::recordForProvider(
            (string) $paymentIntent->id,
            [
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'subscription_id' => $subscription->id,
                'amount' => ($paymentIntent->amount ?? 0) / 100,
                'currency' => $paymentIntent->currency ?? 'usd',
                'card_brand' => data_get($paymentIntent, 'payment_method.card.brand'),
                'card_last4' => data_get($paymentIntent, 'payment_method.card.last4'),
                'status' => $paymentIntent->status === 'succeeded' ? 'succeeded' : 'pending',
                'refunded_amount' => 0,
                'paid_at' => $paymentIntent->status === 'succeeded' ? now() : null,
                'provider_invoice_id' => $invoiceId,
                'period_start' => $subscription->current_period_start,
                'period_end' => $subscription->current_period_end,
            ],
        );
    }
}
