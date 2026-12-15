<?php

namespace Tests\Feature\Billing;

use App\Services\Billing\StripeService;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

/**
 * Before a new web checkout, subscriptions of the same customer that are not paid up are ended
 * in Stripe, so the new plan never bills next to an old one.
 */
class StripeUnpaidSubscriptionsTest extends TestCase
{
    /** @var list<array{string, string}> */
    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.stripe.secret' => 'sk_test_fake']);

        $subscriptions = [
            'sub_unfinished_3ds' => ['status' => 'incomplete', 'invoice' => 'in_first'],
            'sub_unpaid_renewal' => ['status' => 'past_due', 'invoice' => 'in_renewal'],
            'sub_paid' => ['status' => 'active', 'invoice' => 'in_paid'],
        ];

        ApiRequestor::setHttpClient(new class($subscriptions, $this->requests) implements ClientInterface
        {
            /** @param  list<array{string, string}>  $requests */
            public function __construct(private array $subscriptions, private array &$requests) {}

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $path = (string) parse_url($absUrl, PHP_URL_PATH);
                $this->requests[] = [strtoupper($method), $path];

                if ($path === '/v1/subscriptions') {
                    $data = [];
                    foreach ($this->subscriptions as $id => $subscription) {
                        $data[] = ['id' => $id, 'object' => 'subscription', 'status' => $subscription['status']];
                    }

                    return [json_encode(['object' => 'list', 'data' => $data, 'has_more' => false, 'url' => '/v1/subscriptions']), 200, []];
                }

                if (preg_match('#^/v1/subscriptions/([^/]+)$#', $path, $m)) {
                    $subscription = $this->subscriptions[$m[1]];

                    return [json_encode([
                        'id' => $m[1], 'object' => 'subscription', 'status' => strtoupper($method) === 'DELETE' ? 'canceled' : $subscription['status'],
                        'latest_invoice' => ['id' => $subscription['invoice'], 'object' => 'invoice', 'status' => 'open'],
                    ]), 200, []];
                }

                if (preg_match('#^/v1/invoices/([^/]+)/void$#', $path, $m)) {
                    return [json_encode(['id' => $m[1], 'object' => 'invoice', 'status' => 'void']), 200, []];
                }

                return [json_encode(['error' => ['message' => "Unexpected {$method} {$path}"]]), 404, []];
            }
        });
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(null);

        parent::tearDown();
    }

    public function test_an_unfinished_3d_secure_checkout_is_ended_before_a_new_one(): void
    {
        $ended = app(StripeService::class)->endUnpaidSubscriptions('cus_member');

        $this->assertSame(['sub_unfinished_3ds', 'sub_unpaid_renewal'], $ended);

        // Its first invoice can no longer be paid by a late approval in the banking app.
        $this->assertContains(['DELETE', '/v1/subscriptions/sub_unfinished_3ds'], $this->requests);
        $this->assertContains(['POST', '/v1/invoices/in_first/void'], $this->requests);

        // A paid subscription is left alone (checkout refuses to start next to it instead).
        $this->assertNotContains(['DELETE', '/v1/subscriptions/sub_paid'], $this->requests);
    }
}
