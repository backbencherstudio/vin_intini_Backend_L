<?php

namespace App\Services\Billing;

use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Carbon;
use Stripe\Checkout\Session;
use Stripe\Coupon;
use Stripe\Customer;
use Stripe\Event;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Invoice;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod;
use Stripe\Price;
use Stripe\Product;
use Stripe\SetupIntent;
use Stripe\Stripe;
use Stripe\StripeClient;
use Stripe\StripeObject;
use Stripe\Subscription as StripeSubscription;
use Stripe\Util\ApiVersion;
use Stripe\Webhook;
use Stripe\WebhookEndpoint;

class StripeService
{
    public function __construct()
    {
        Stripe::setApiKey(config('services.stripe.secret'));
    }

    public function createProduct(string $name, ?string $description, array $features, ?array $options = null): Product
    {
        return Product::create([
            'name' => $name,
            'description' => $description,
            'metadata' => [
                'features' => implode(',', $features),
            ],
        ], $options ?? []);
    }

    public function createPrice(
        int $unitAmount,
        string $currency,
        string $interval,
        string $productId,
        ?array $options = null,
    ): Price {
        return Price::create([
            'unit_amount' => $unitAmount,
            'currency' => $currency,
            'recurring' => ['interval' => $interval],
            'product' => $productId,
        ], $options ?? []);
    }

    public function updateProduct(string $productId, array $data): Product
    {
        return Product::update($productId, $data);
    }

    public function archivePrice(string $priceId): Price
    {
        return Price::update($priceId, ['active' => false]);
    }

    public function retrievePrice(string $priceId): Price
    {
        return $this->client()->prices->retrieve($priceId);
    }

    /**
     * @return list<WebhookEndpoint>
     */
    public function webhookEndpoints(): array
    {
        return array_values($this->client()->webhookEndpoints->all(['limit' => 100])->data);
    }

    /**
     * @param  list<string>  $events
     */
    public function createWebhookEndpoint(string $url, array $events): WebhookEndpoint
    {
        return $this->client()->webhookEndpoints->create([
            'url' => $url,
            'enabled_events' => $events,
            // The payload shape the installed SDK (and our handlers) are written for.
            'api_version' => ApiVersion::CURRENT,
            'description' => 'Mind Unite subscriptions and boosts',
        ]);
    }

    /**
     * @param  list<string>  $events
     */
    public function updateWebhookEndpoint(string $endpointId, array $events): WebhookEndpoint
    {
        return $this->client()->webhookEndpoints->update($endpointId, [
            'enabled_events' => $events,
            'disabled' => false,
        ]);
    }

    public function getOrCreateCustomer(User $user): Customer
    {
        if ($user->stripe_customer_id) {
            try {
                $customer = Customer::retrieve($user->stripe_customer_id);

                if (! ($customer->deleted ?? false)) {
                    return $customer;
                }
            } catch (InvalidRequestException $e) {
                // Made in another Stripe account (test mode, before the live keys) or deleted there:
                // start a fresh customer in the account we charge with now.
                if ($e->getHttpStatus() !== 404) {
                    throw $e;
                }
            }
        }

        $customer = Customer::create([
            'email' => $user->email,
            'name' => trim($user->first_name.' '.$user->last_name),
            'metadata' => [
                'user_id' => (string) $user->id,
            ],
        ]);

        $user->update(['stripe_customer_id' => $customer->id]);

        return $customer;
    }

    /** Keep the billing email on the Stripe customer in step with the account email. */
    public function updateCustomerEmail(string $customerId, string $email): Customer
    {
        return Customer::update($customerId, ['email' => $email]);
    }

    public function attachPaymentMethod(string $paymentMethodId, string $customerId): PaymentMethod
    {
        return PaymentMethod::retrieve($paymentMethodId)->attach(['customer' => $customerId]);
    }

    public function createSubscription(
        Plan $plan,
        string $customerId,
        int $userId,
        string $paymentMethodId,
    ): StripeSubscription {
        $params = [
            'customer' => $customerId,
            'items' => [
                ['price' => $plan->stripe_price_id],
            ],
            'default_payment_method' => $paymentMethodId,
            'payment_settings' => [
                'save_default_payment_method' => 'on_subscription',
            ],
            'metadata' => [
                'user_id' => (string) $userId,
                'plan_id' => (string) $plan->id,
                'registration_flow' => 'subscription',
            ],
            // Since API 2025-03-31 an invoice has no payment_intent: it lists its payments, and
            // confirmation_secret holds the client secret when the card needs 3D Secure.
            'expand' => [
                'latest_invoice.payments',
                'latest_invoice.confirmation_secret',
            ],
        ];

        if ($plan->hasActiveDiscount()) {
            $couponId = $this->getOrCreateOneTimeCoupon((float) $plan->discount_percent);
            $params['discounts'] = [['coupon' => $couponId]];
        }

        return StripeSubscription::create($params);
    }

    public function getOrCreateOneTimeCoupon(float $percentOff): string
    {
        $normalized = round($percentOff, 2);
        $couponId = 'plan_once_'.str_replace('.', '_', number_format($normalized, 2, '.', ''));

        try {
            $existing = Coupon::retrieve($couponId);
            if ($existing && $existing->valid) {
                return $existing->id;
            }
        } catch (ApiErrorException) {
            // Coupon does not exist yet; create it below.
        }

        $label = rtrim(rtrim(number_format($normalized, 2, '.', ''), '0'), '.');
        $coupon = Coupon::create([
            'id' => $couponId,
            'percent_off' => $normalized,
            'duration' => 'once',
            'name' => "{$label}% Off (First Billing Cycle)",
        ]);

        return $coupon->id;
    }

    public function cancelSubscription(string $subscriptionId, bool $atPeriodEnd = true): StripeSubscription
    {
        return StripeSubscription::update($subscriptionId, ['cancel_at_period_end' => $atPeriodEnd]);
    }

    /**
     * End the subscription now: no further charges or retries. (cancelSubscription() only schedules it.)
     */
    public function cancelSubscriptionNow(string $subscriptionId): StripeSubscription
    {
        return StripeSubscription::retrieve($subscriptionId)->cancel();
    }

    public function constructEvent(string $payload, string $signature): Event
    {
        $secret = (string) config('services.stripe.webhook_secret');

        // An empty secret would make every signature "valid" (HMAC with an empty key).
        if ($secret === '') {
            throw new SignatureVerificationException('Stripe webhook secret is not configured.');
        }

        return Webhook::constructEvent($payload, $signature, $secret);
    }

    /**
     * Stripe subscriptions of this customer that still bill or grant access.
     *
     * @return list<string>
     */
    public function liveSubscriptionIds(string $customerId): array
    {
        $subscriptions = StripeSubscription::all(['customer' => $customerId, 'status' => 'all', 'limit' => 20]);

        return collect($subscriptions->data)
            ->filter(fn ($subscription): bool => in_array($subscription->status, ['active', 'trialing', 'past_due', 'unpaid'], true))
            ->map(fn ($subscription): string => (string) $subscription->id)
            ->values()
            ->all();
    }

    /**
     * End this customer's subscriptions that are not paid up, so a fresh checkout cannot leave an
     * old one billing next to the new plan. Returns the ids it ended.
     *
     * That includes a checkout whose 3D Secure step was never finished (`incomplete`): its first
     * invoice stays payable for about a day, and a late approval in the banking app would start a
     * second subscription that renews every month alongside the new one.
     *
     * @return list<string>
     */
    public function endUnpaidSubscriptions(string $customerId): array
    {
        $subscriptions = StripeSubscription::all(['customer' => $customerId, 'status' => 'all', 'limit' => 20]);
        $ended = [];

        foreach ($subscriptions->data as $subscription) {
            if (in_array($subscription->status, ['incomplete', 'past_due', 'unpaid'], true)) {
                $this->endUnpaidSubscription((string) $subscription->id);
                $ended[] = (string) $subscription->id;
            }
        }

        return $ended;
    }

    /**
     * End a subscription now and void its unpaid invoice: Stripe stops retrying, and the amount
     * for a period the member never had can no longer be collected.
     */
    public function endUnpaidSubscription(string $subscriptionId): void
    {
        $subscription = $this->client()->subscriptions->retrieve($subscriptionId, ['expand' => ['latest_invoice']]);

        if (! in_array($subscription->status, ['canceled', 'incomplete_expired'], true)) {
            $this->client()->subscriptions->cancel($subscriptionId);
        }

        $invoiceId = data_get($subscription, 'latest_invoice.id');

        if ($invoiceId && data_get($subscription, 'latest_invoice.status') === 'open') {
            try {
                $this->client()->invoices->voidInvoice((string) $invoiceId);
            } catch (InvalidRequestException) {
                // It was paid or voided a moment ago: nothing is left to collect either way.
            }
        }
    }

    /** A SetupIntent that saves a new card for future renewals (with 3D Secure if the bank asks). */
    public function createCardSetupIntent(string $customerId): SetupIntent
    {
        return $this->client()->setupIntents->create([
            'customer' => $customerId,
            'payment_method_types' => ['card'],
            'usage' => 'off_session',
            'metadata' => ['purpose' => 'subscription_card_update'],
        ]);
    }

    public function retrievePaymentMethod(string $paymentMethodId): PaymentMethod
    {
        return $this->client()->paymentMethods->retrieve($paymentMethodId);
    }

    /** Charge future renewals (and the customer's other invoices) to this card. */
    public function useCardForSubscription(string $customerId, string $subscriptionId, string $paymentMethodId): void
    {
        $this->client()->customers->update($customerId, [
            'invoice_settings' => ['default_payment_method' => $paymentMethodId],
        ]);
        $this->client()->subscriptions->update($subscriptionId, [
            'default_payment_method' => $paymentMethodId,
        ]);
    }

    /** The subscription with its latest invoice and the card it bills, for the billing page. */
    public function retrieveSubscriptionForBilling(string $subscriptionId): StripeSubscription
    {
        return $this->client()->subscriptions->retrieve($subscriptionId, [
            'expand' => ['latest_invoice', 'default_payment_method', 'customer.invoice_settings.default_payment_method'],
        ]);
    }

    /** Pay an open invoice now with the given card. Throws CardException when the bank declines or asks for 3D Secure. */
    public function payInvoice(string $invoiceId, string $paymentMethodId): Invoice
    {
        return $this->client()->invoices->pay($invoiceId, [
            'payment_method' => $paymentMethodId,
            'expand' => ['payments'],
        ]);
    }

    /** The client secret the browser needs to finish 3D Secure for an invoice's payment. */
    public function invoiceConfirmationSecret(string $invoiceId): ?string
    {
        $invoice = $this->client()->invoices->retrieve($invoiceId, ['expand' => ['confirmation_secret']]);

        return data_get($invoice, 'confirmation_secret.client_secret');
    }

    public function retrieveInvoice(string $invoiceId): Invoice
    {
        return $this->client()->invoices->retrieve($invoiceId, ['expand' => ['payments']]);
    }

    public function retrieveSession(string $sessionId): Session
    {
        // An invoice has no payment_intent since API 2025-03-31 (the version our webhook uses), and
        // asking Stripe to expand a field that does not exist fails the whole request.
        return $this->client()->checkout->sessions->retrieve($sessionId, [
            'expand' => [
                'subscription',
                'payment_intent',
                'payment_intent.payment_method',
            ],
        ]);
    }

    /**
     * Paid invoices of a subscription, newest first, to recover payments whose webhook never arrived.
     *
     * @return list<StripeObject>
     */
    public function paidInvoicesForSubscription(string $subscriptionId, Carbon $since): array
    {
        $invoices = $this->client()->invoices->all([
            'subscription' => $subscriptionId,
            'status' => 'paid',
            'created' => ['gte' => $since->getTimestamp()],
            'limit' => 100,
        ]);

        return array_values($invoices->data);
    }

    /**
     * A page where the member can see and download what they paid: Stripe's hosted invoice for a
     * subscription payment (it offers the invoice and receipt PDFs), or the card receipt otherwise.
     */
    public function receiptUrl(string $providerTransactionId, ?string $invoiceId): ?string
    {
        $invoiceId ??= str_starts_with($providerTransactionId, 'inv_') ? substr($providerTransactionId, 4) : null;

        if ($invoiceId) {
            return $this->client()->invoices->retrieve($invoiceId)->hosted_invoice_url ?? null;
        }

        if (! str_starts_with($providerTransactionId, 'pi_')) {
            return null;
        }

        $paymentIntent = $this->client()->paymentIntents->retrieve($providerTransactionId, ['expand' => ['latest_charge']]);

        return data_get($paymentIntent, 'latest_charge.receipt_url');
    }

    public function retrieveSubscription(string $subscriptionId): StripeSubscription
    {
        return $this->client()->subscriptions->retrieve($subscriptionId);
    }

    public function hydrateSubscriptionDates(Subscription $subscription): void
    {
        // An incomplete subscription is waiting on 3D Secure: ask Stripe whether it went through.
        $awaitingPayment = $subscription->status === 'incomplete';
        // An ended subscription cannot change again; asking Stripe on every page view only costs time.
        $hasEnded = in_array($subscription->status, ['canceled', 'expired', 'incomplete_expired'], true);

        if ($hasEnded
            || ($subscription->current_period_end?->greaterThan(now()) && ! $awaitingPayment)
            || $subscription->platform !== 'stripe'
            || ! $subscription->provider_subscription_id) {
            return;
        }

        try {
            $stripeSubscription = $this->retrieveSubscription($subscription->provider_subscription_id);
        } catch (ApiErrorException) {
            return;
        }

        [$periodStart, $periodEnd] = $this->periodDatesFromSubscription($stripeSubscription);

        $subscription->update([
            'status' => $stripeSubscription->status ?? $subscription->status,
            'current_period_start' => $periodStart,
            'current_period_end' => $periodEnd,
            'cancel_at_period_end' => (bool) $stripeSubscription->cancel_at_period_end,
            'canceled_at' => $this->fromTimestamp(data_get($stripeSubscription, 'canceled_at')),
            'ends_at' => $this->fromTimestamp(data_get($stripeSubscription, 'ended_at')),
        ]);
    }

    public function periodDatesFromSubscription(StripeObject $stripeSubscription): array
    {
        $periodStart = $this->fromTimestamp(data_get($stripeSubscription, 'current_period_start'))
            ?? $this->fromTimestamp(data_get($stripeSubscription, 'items.data.0.current_period_start'));
        $periodEnd = $this->fromTimestamp(data_get($stripeSubscription, 'current_period_end'))
            ?? $this->fromTimestamp(data_get($stripeSubscription, 'items.data.0.current_period_end'));

        if (! $periodEnd instanceof Carbon) {
            $anchor = $this->fromTimestamp(data_get($stripeSubscription, 'billing_cycle_anchor'));

            if ($anchor instanceof Carbon) {
                $periodStart ??= $anchor;
                $periodEnd = $this->billingCycle($stripeSubscription) === 'yearly'
                    ? $anchor->copy()->addYear()
                    : $anchor->copy()->addMonth();
            }
        }

        return [$periodStart, $periodEnd];
    }

    private function billingCycle(StripeObject $stripeSubscription): ?string
    {
        $priceId = data_get($stripeSubscription, 'items.data.0.price.id');

        return $priceId
            ? Plan::where('stripe_price_id', (string) $priceId)->value('billing_cycle')
            : null;
    }

    public function createPaymentIntent(
        int $amountInCents,
        string $currency,
        string $customerId,
        string $paymentMethodId,
        array $metadata = [],
        bool $confirm = true,
        ?string $idempotencyKey = null,
        ?string $description = null,
    ): PaymentIntent {
        $options = [];
        if ($idempotencyKey) {
            $options['idempotency_key'] = $idempotencyKey;
        }

        return $this->client()->paymentIntents->create(array_filter([
            'amount' => $amountInCents,
            'currency' => strtolower($currency),
            'customer' => $customerId,
            'payment_method' => $paymentMethodId,
            'confirm' => $confirm,
            'automatic_payment_methods' => [
                'enabled' => true,
                'allow_redirects' => 'never',
            ],
            'metadata' => $metadata,
            // Shown in the Stripe dashboard's payment list and on the receipt.
            'description' => $description,
            'expand' => ['payment_method'],
        ], fn ($value): bool => $value !== null), $options);
    }

    public function retrievePaymentIntent(string $paymentIntentId): PaymentIntent
    {
        return $this->client()->paymentIntents->retrieve($paymentIntentId, [
            'expand' => ['payment_method'],
        ]);
    }

    /**
     * Since API 2025-03-31 an invoice no longer names its payment intent; its invoice payments do.
     */
    public function paymentIntentIdForInvoice(string $invoiceId): ?string
    {
        $payments = $this->client()->invoicePayments->all(['invoice' => $invoiceId, 'limit' => 10]);

        foreach ($payments->data as $payment) {
            $paymentIntentId = data_get($payment, 'payment.payment_intent');

            if ($paymentIntentId && ($payment->status ?? null) === 'paid') {
                return is_string($paymentIntentId) ? $paymentIntentId : data_get($paymentIntentId, 'id');
            }
        }

        return null;
    }

    public function findPaymentIntentBySession(string $sessionId, string $customerId): ?PaymentIntent
    {
        $paymentIntents = $this->client()->paymentIntents->all([
            'customer' => $customerId,
            'limit' => 10,
            'expand' => ['data.payment_method'],
        ]);

        foreach ($paymentIntents->data as $paymentIntent) {
            if (($paymentIntent->payment_details->order_reference ?? null) === $sessionId) {
                return $paymentIntent;
            }
        }

        return null;
    }

    private function client(): StripeClient
    {
        return new StripeClient(config('services.stripe.secret'));
    }

    private function fromTimestamp(mixed $timestamp): ?Carbon
    {
        return $timestamp ? now()->createFromTimestamp($timestamp) : null;
    }
}
