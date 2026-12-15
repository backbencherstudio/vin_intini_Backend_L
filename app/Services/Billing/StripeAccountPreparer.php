<?php

namespace App\Services\Billing;

use App\Http\Controllers\Api\StripeWebhookController;
use App\Jobs\ProvisionPlan;
use App\Models\Plan;
use App\Models\User;
use App\Notifications\AdminBillingAlertNotification;
use App\Services\Settings\IntegrationSettingsService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Stripe\Exception\InvalidRequestException;
use Throwable;

/**
 * Gets a Stripe account ready to take payments as soon as an admin saves its secret key: every plan
 * gets a product and a price at its current amount in that account, and the webhook endpoint is
 * created with the events we handle (its signing secret is saved to the settings). Safe to run
 * again: what is already right is left alone.
 */
class StripeAccountPreparer
{
    public function __construct(private readonly IntegrationSettingsService $settings) {}

    /**
     * @return array{ready: bool, plans: list<string>, webhook: string, problems: list<string>}
     */
    public function prepare(bool $notifyAdmins = true): array
    {
        // A queue worker may still hold the keys from before the save.
        $this->settings->applyOverrides(! app()->environment('testing'));

        if (blank(config('services.stripe.secret'))) {
            return ['ready' => false, 'plans' => [], 'webhook' => 'skipped', 'problems' => ['No Stripe secret key is saved.']];
        }

        // Built now, so it uses the key just loaded.
        $stripe = app(StripeService::class);
        $problems = [];
        $plans = [];

        // Only the plans on sale: a retired plan has nothing to sell in a new account.
        foreach (Plan::where('status', 'active')->orderBy('sort_order')->orderBy('id')->get() as $plan) {
            try {
                $plans[] = $this->preparePlan($stripe, $plan);
            } catch (Throwable $e) {
                report($e);
                $problems[] = "Plan \"{$plan->name}\" could not be set up in Stripe: {$e->getMessage()}";
            }
        }

        try {
            $webhook = $this->prepareWebhook($stripe, $problems);
        } catch (Throwable $e) {
            report($e);
            $webhook = 'failed';
            $problems[] = "The webhook could not be set up: {$e->getMessage()}";
        }

        $result = ['ready' => $problems === [], 'plans' => $plans, 'webhook' => $webhook, 'problems' => $problems];

        Log::info('Stripe account prepared.', $result);

        if ($notifyAdmins) {
            $this->notifyAdmins($result);
        }

        return $result;
    }

    private function preparePlan(StripeService $stripe, Plan $plan): string
    {
        $recreatePrice = false;

        if ($plan->stripe_price_id) {
            try {
                $price = $stripe->retrievePrice($plan->stripe_price_id);
                $productId = is_string($price->product) ? $price->product : $price->product?->id;

                if ($productId && $plan->stripe_product_id !== $productId) {
                    $plan->update(['stripe_product_id' => $productId]);
                }

                // A price that no longer matches the plan (or was archived) is replaced; members
                // already on the old price keep it.
                $recreatePrice = ! $price->active
                    || (int) $price->unit_amount !== (int) round((float) $plan->billing_rate * 100)
                    || strtolower((string) $price->currency) !== 'usd'
                    || data_get($price, 'recurring.interval') !== ($plan->billing_cycle === 'yearly' ? 'year' : 'month');
            } catch (InvalidRequestException $e) {
                if ($e->getHttpStatus() !== 404) {
                    throw $e;
                }

                // Created in another Stripe account (test mode): make it again in this one.
                $plan->update(['stripe_product_id' => null, 'stripe_price_id' => null]);
            }
        }

        $plan->refresh();

        if ($plan->stripe_product_id && $plan->stripe_price_id && ! $recreatePrice) {
            return "{$plan->name}: ready";
        }

        $wasMissing = ! $plan->stripe_price_id;
        ProvisionPlan::dispatchSync($plan, false, [], $recreatePrice);

        return $wasMissing ? "{$plan->name}: created" : "{$plan->name}: price updated";
    }

    /**
     * @param  list<string>  $problems
     */
    private function prepareWebhook(StripeService $stripe, array &$problems): string
    {
        $url = rtrim((string) config('app.url'), '/').'/api/webhooks/stripe';

        if (! str_starts_with($url, 'https://')) {
            // Stripe only delivers to public HTTPS addresses (a developer machine has none).
            return 'skipped: the site address is not HTTPS';
        }

        $existing = collect($stripe->webhookEndpoints())->first(fn ($endpoint): bool => rtrim((string) $endpoint->url, '/') === $url);

        if (! $existing) {
            $endpoint = $stripe->createWebhookEndpoint($url, StripeWebhookController::EVENTS);
            // Stripe shows the signing secret only now: keep it.
            $this->settings->set('stripe_webhook_secret', (string) $endpoint->secret, 'Stripe');

            return 'created';
        }

        $enabled = (array) ($existing->enabled_events ?? []);
        $missing = in_array('*', $enabled, true) ? [] : array_diff(StripeWebhookController::EVENTS, $enabled);
        $isDisabled = ($existing->status ?? 'enabled') !== 'enabled';

        if ($missing !== [] || $isDisabled) {
            $events = in_array('*', $enabled, true) ? ['*'] : array_values(array_unique([...$enabled, ...StripeWebhookController::EVENTS]));
            $stripe->updateWebhookEndpoint($existing->id, $events);
        }

        // Only a secret saved in Settings counts: one left in .env may belong to another account.
        if (blank($this->settings->all()['stripe_webhook_secret'] ?? null)) {
            $problems[] = 'A webhook for this site already exists in Stripe, but its signing secret is not saved. Copy it from Stripe (Developers > Webhooks) into Settings > Integrations > Stripe webhook secret.';

            return 'exists, signing secret missing';
        }

        return $missing === [] ? 'ready' : 'events updated';
    }

    /**
     * @param  array{ready: bool, plans: list<string>, webhook: string, problems: list<string>}  $result
     */
    private function notifyAdmins(array $result): void
    {
        $admins = User::query()
            ->whereHas('roles', fn ($query) => $query->where('name', 'admin'))
            ->where('is_suspended', false)
            ->get();

        if ($admins->isEmpty()) {
            return;
        }

        // Restricted keys (rk_live_) are live too, not only secret keys (sk_live_).
        $mode = preg_match('/^(sk|rk)_live_/', (string) config('services.stripe.secret')) === 1 ? 'live' : 'test';

        Notification::send($admins, new AdminBillingAlertNotification(
            event: $result['ready'] ? 'stripe_ready' : 'stripe_setup_problem',
            title: $result['ready'] ? 'Stripe is ready' : 'Stripe setup needs attention',
            body: $result['ready']
                ? 'Stripe ('.$mode.' mode) is connected: '.count($result['plans']).' plan(s) are ready to sell and the webhook is set up.'
                : implode(' ', $result['problems']),
            actionUrl: $result['ready'] ? '/dashboard/subscription' : '/dashboard/settings/integrations',
            isHighPriority: ! $result['ready'],
            details: ['stripe_mode' => $mode, 'plans' => $result['plans'], 'webhook' => $result['webhook']],
        ));
    }
}
