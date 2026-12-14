<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AdCampaign;
use App\Services\Billing\BillingWebhookService;
use App\Services\Billing\ProductBoostPaymentService;
use App\Services\Billing\StripeService;
use App\Services\Billing\WebhookLoggerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Stripe\Exception\SignatureVerificationException;

class StripeWebhookController extends Controller
{
    /** The events handled below: the Stripe webhook endpoint must send all of them. */
    public const EVENTS = [
        'checkout.session.completed',
        'customer.subscription.updated',
        'customer.subscription.deleted',
        'payment_intent.succeeded',
        'payment_intent.payment_failed',
        'charge.refunded',
        'invoice.paid',
        'invoice.payment_failed',
    ];

    public function __construct(
        private readonly StripeService $stripe,
        private readonly BillingWebhookService $billing,
        private readonly WebhookLoggerService $logger,
        private readonly ProductBoostPaymentService $boostPayment,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $payload = $request->getContent();
        $signature = $request->header('Stripe-Signature');

        try {
            $event = $this->stripe->constructEvent($payload, (string) $signature);
        } catch (SignatureVerificationException $e) {
            $log = $this->logger->logReceived('stripe', null, null, $payload);
            $this->logger->markFailed($log, 'Invalid signature: '.$e->getMessage());

            return response()->json(['error' => 'Invalid signature'], 400);
        } catch (\Exception $e) {
            $log = $this->logger->logReceived('stripe', null, null, $payload);
            $this->logger->markFailed($log, 'Invalid payload: '.$e->getMessage());

            return response()->json(['error' => 'Invalid payload'], 400);
        }

        $log = $this->logger->logReceived(
            provider: 'stripe',
            eventType: $event->type,
            eventId: $event->id,
            payload: $payload,
        );

        try {
            match ($event->type) {
                'checkout.session.completed' => $this->billing->handleCheckoutCompleted($event->data->object),
                'customer.subscription.updated' => $this->billing->handleSubscriptionUpdated($event->data->object, $this->createdAt($event)),
                'customer.subscription.deleted' => $this->billing->handleSubscriptionDeleted($event->data->object, $this->createdAt($event)),
                'payment_intent.succeeded' => $this->handlePaymentIntentSucceeded($event->data->object),
                'payment_intent.payment_failed' => $this->billing->handlePaymentIntentFailed($event->data->object),
                'charge.refunded' => $this->billing->handleChargeRefunded($event->data->object),
                'invoice.paid' => $this->billing->handleInvoicePaid($event->data->object),
                'invoice.payment_failed' => $this->billing->handleInvoicePaymentFailed($event->data->object),
                default => null,
            };

            $this->logger->markProcessed($log);
        } catch (\Throwable $e) {
            $this->logger->markFailed($log, $e);

            throw $e;
        }

        return response()->json(['received' => true], 200);
    }

    private function createdAt(object $event): ?int
    {
        return isset($event->created) ? (int) $event->created : null;
    }

    protected function handlePaymentIntentSucceeded(object $paymentIntent): void
    {
        $intentId = $paymentIntent->id ?? null;
        if (! $intentId) {
            return;
        }

        $campaign = AdCampaign::where('stripe_payment_intent_id', $intentId)->first();
        if ($campaign) {
            $this->boostPayment->activatePendingStripeCampaign($campaign, $paymentIntent);
        }
    }
}
