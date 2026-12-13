<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Subscription;
use App\Services\Billing\BillingWebhookService;
use App\Services\Billing\StripeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\CardException;
use Stripe\Subscription as StripeSubscription;

/**
 * The card a member's Stripe subscription renews with: show it, replace it, and when a renewal
 * failed, pay the unpaid invoice with the new card straight away so the plan comes back on.
 *
 * The browser saves the card with a SetupIntent (setup), which runs 3D Secure when the bank asks,
 * then sends the saved card here (update).
 */
class SubscriptionPaymentMethodController extends Controller
{
    /** Stripe statuses of a subscription that is over: there is no card to change. */
    private const ENDED_STATUSES = ['canceled', 'incomplete_expired', 'expired'];

    private const UNPAID_STATUSES = ['past_due', 'unpaid'];

    public function __construct(
        private readonly StripeService $stripe,
        private readonly BillingWebhookService $billing,
    ) {}

    public function show(Request $request, Subscription $subscription): JsonResponse
    {
        if ($denied = $this->deny($request, $subscription)) {
            return $denied;
        }

        try {
            $stripeSubscription = $this->stripe->retrieveSubscriptionForBilling((string) $subscription->provider_subscription_id);
        } catch (ApiErrorException $e) {
            Log::warning('Could not load the subscription card.', ['subscription_id' => $subscription->id, 'error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => 'We could not load your card right now. Please try again in a few minutes.'], 422);
        }

        $card = data_get($stripeSubscription, 'default_payment_method.card')
            ?? data_get($stripeSubscription, 'customer.invoice_settings.default_payment_method.card');

        return response()->json([
            'success' => true,
            'data' => [
                'card' => $card ? [
                    'brand' => data_get($card, 'brand'),
                    'last4' => data_get($card, 'last4'),
                    'exp_month' => data_get($card, 'exp_month'),
                    'exp_year' => data_get($card, 'exp_year'),
                ] : null,
            ],
        ], 200);
    }

    /** Start saving a new card: the browser confirms the returned SetupIntent with the card details. */
    public function setup(Request $request, Subscription $subscription): JsonResponse
    {
        if ($denied = $this->deny($request, $subscription)) {
            return $denied;
        }

        try {
            $stripeSubscription = $this->stripe->retrieveSubscriptionForBilling((string) $subscription->provider_subscription_id);

            if (in_array($stripeSubscription->status, self::ENDED_STATUSES, true)) {
                return $this->endedResponse();
            }

            $setupIntent = $this->stripe->createCardSetupIntent($this->customerId($stripeSubscription));
        } catch (ApiErrorException $e) {
            Log::warning('Could not start a card update.', ['subscription_id' => $subscription->id, 'error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => 'We could not start the card update right now. Please try again in a few minutes.'], 422);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'client_secret' => $setupIntent->client_secret,
                'stripe_public_key' => config('services.stripe.key'),
            ],
        ], 200);
    }

    /**
     * Use the saved card from now on. If a renewal is unpaid, charge it now: the answer is "paid",
     * "requires_action" (the browser finishes 3D Secure, then calls this again) or a decline.
     */
    public function update(Request $request, Subscription $subscription): JsonResponse
    {
        $validated = $request->validate([
            'payment_method' => ['required', 'string', 'starts_with:pm_', 'max:255'],
        ]);

        if ($denied = $this->deny($request, $subscription)) {
            return $denied;
        }

        // Two quick taps must not charge the unpaid invoice twice.
        $lock = Cache::lock('subscription-card:'.$subscription->id, 60);

        if (! $lock->get()) {
            return response()->json(['success' => false, 'message' => 'Your card is already being updated. Please wait a moment.'], 429);
        }

        try {
            return $this->useCard($subscription, $validated['payment_method']);
        } catch (ApiErrorException $e) {
            Log::warning('Subscription card update failed.', ['subscription_id' => $subscription->id, 'error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => 'We could not update your card right now. Please try again in a few minutes.'], 422);
        } finally {
            $lock->release();
        }
    }

    private function useCard(Subscription $subscription, string $paymentMethodId): JsonResponse
    {
        $stripeSubscription = $this->stripe->retrieveSubscriptionForBilling((string) $subscription->provider_subscription_id);

        if (in_array($stripeSubscription->status, self::ENDED_STATUSES, true)) {
            return $this->endedResponse();
        }

        $customerId = $this->customerId($stripeSubscription);
        $paymentMethod = $this->stripe->retrievePaymentMethod($paymentMethodId);

        // The SetupIntent attached the card to this member's customer; any other card is not theirs to use.
        if (data_get($paymentMethod, 'customer') !== $customerId) {
            return response()->json(['success' => false, 'message' => 'We could not verify this card. Please enter it again.'], 422);
        }

        $this->stripe->useCardForSubscription($customerId, (string) $stripeSubscription->id, $paymentMethodId);

        $invoiceId = data_get($stripeSubscription, 'latest_invoice.id');
        $invoiceStatus = data_get($stripeSubscription, 'latest_invoice.status');

        if ($invoiceId && $invoiceStatus === 'open' && in_array($stripeSubscription->status, self::UNPAID_STATUSES, true)) {
            try {
                $invoice = $this->stripe->payInvoice((string) $invoiceId, $paymentMethodId);
            } catch (CardException $e) {
                if ($e->getStripeCode() === 'invoice_payment_intent_requires_action') {
                    $clientSecret = $this->stripe->invoiceConfirmationSecret((string) $invoiceId);

                    if ($clientSecret) {
                        return response()->json([
                            'success' => true,
                            'message' => 'Your bank needs to confirm this payment.',
                            'data' => ['status' => 'requires_action', 'payment_intent_client_secret' => $clientSecret],
                        ], 200);
                    }
                }

                // Card errors are written for the cardholder ("Your card has insufficient funds."): safe to show.
                $reason = $e->getMessage() ?: 'Your card was declined.';

                return response()->json([
                    'success' => false,
                    'message' => "Your card was saved, but the payment didn't go through: {$reason}",
                    'data' => ['reason' => 'card_declined'],
                ], 422);
            }

            $this->billing->handleInvoicePaid($invoice);

            return $this->paidResponse();
        }

        // The bank's 3D Secure check finished, or Stripe's own retry went through: catch our record up now.
        if ($invoiceId && $invoiceStatus === 'paid' && in_array($subscription->status, self::UNPAID_STATUSES, true)) {
            $this->billing->handleInvoicePaid($this->stripe->retrieveInvoice((string) $invoiceId));

            return $this->paidResponse();
        }

        return response()->json([
            'success' => true,
            'message' => 'Your card was updated. Your next renewal will be charged to it.',
            'data' => ['status' => 'updated'],
        ], 200);
    }

    private function deny(Request $request, Subscription $subscription): ?JsonResponse
    {
        if ($subscription->user_id !== $request->user()->id) {
            return response()->json(['success' => false, 'message' => 'This subscription does not belong to you.'], 403);
        }

        if ($subscription->platform !== 'stripe' || ! $subscription->provider_subscription_id) {
            return response()->json(['success' => false, 'message' => 'This subscription is not paid by card here.'], 422);
        }

        if (in_array($subscription->status, self::ENDED_STATUSES, true)) {
            return $this->endedResponse();
        }

        return null;
    }

    private function customerId(StripeSubscription $stripeSubscription): string
    {
        $customer = $stripeSubscription->customer;

        return is_string($customer) ? $customer : (string) data_get($customer, 'id');
    }

    private function endedResponse(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => 'This subscription has ended. Choose a plan to subscribe again.'], 422);
    }

    private function paidResponse(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Your card was updated and the payment went through. Your plan is active again.',
            'data' => ['status' => 'paid'],
        ], 200);
    }
}
