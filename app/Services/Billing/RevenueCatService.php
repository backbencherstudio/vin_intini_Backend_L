<?php

namespace App\Services\Billing;

use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class RevenueCatService
{
    public function __construct(
        private readonly string $apiKey = '',
        private readonly string $projectId = '',
        private readonly string $baseUrl = 'https://api.revenuecat.com',
    ) {}

    public function getApiKey(): string
    {
        return (string) (config('revenuecat.api_key') ?: $this->apiKey);
    }

    public function getProjectId(): string
    {
        return (string) (config('revenuecat.project_id') ?: $this->projectId);
    }

    public function getBaseUrl(): string
    {
        return (string) (config('revenuecat.base_url') ?: $this->baseUrl);
    }

    /**
     * Resolve the RevenueCat app user id for a local user based on config.
     */
    public function appUserIdFor(User $user): string
    {
        return config('revenuecat.app_user_id_strategy') === 'email'
            ? $user->email
            : (string) $user->id;
    }

    public function createCustomer(string $appUserId, array $attributes = []): array
    {
        return $this->post("/v2/projects/{$this->getProjectId()}/customers", array_merge(
            ['app_user_id' => $appUserId],
            $attributes,
        ));
    }

    public function getCustomer(string $appUserId): array
    {
        return $this->get("/v2/projects/{$this->getProjectId()}/customers/".rawurlencode($appUserId));
    }

    public function getCustomerSubscriptions(string $appUserId): array
    {
        return $this->get("/v2/projects/{$this->getProjectId()}/customers/".rawurlencode($appUserId).'/subscriptions');
    }

    /**
     * Revoke entitlements that were granted through RevenueCat (promotional grants). An
     * entitlement bought in the App Store or Google Play cannot be revoked this way: only the
     * member can cancel it in the store, and only the store can refund it.
     *
     * @param  array<int, string>  $entitlementIds
     * @return list<array<string, mixed>>
     */
    public function revokeEntitlements(string $appUserId, array $entitlementIds): array
    {
        return array_map(
            fn (string $entitlementId): array => $this->post(
                "/v2/projects/{$this->getProjectId()}/customers/".rawurlencode($appUserId).'/actions/revoke_granted_entitlement',
                ['entitlement_id' => $entitlementId],
            ),
            array_values($entitlementIds),
        );
    }

    public function getProducts(): array
    {
        return $this->get("/v2/projects/{$this->getProjectId()}/products");
    }

    /**
     * List the apps in the project. Each item exposes its `id` and `type`
     * (e.g. `test_store`, `app_store`, `play_store`), which drives how
     * store products may be created for it.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getApps(): array
    {
        return $this->listAll("/v2/projects/{$this->getProjectId()}/apps");
    }

    public function getProduct(string $productId): array
    {
        return $this->get("/v2/projects/{$this->getProjectId()}/products/{$productId}");
    }

    public function getEntitlements(): array
    {
        return $this->get("/v2/projects/{$this->getProjectId()}/entitlements");
    }

    public function createEntitlement(string $lookupKey, string $displayName): array
    {
        return $this->post("/v2/projects/{$this->getProjectId()}/entitlements", [
            'lookup_key' => $lookupKey,
            'display_name' => $displayName,
        ]);
    }

    public function updateEntitlement(string $entitlementId, string $displayName): array
    {
        return $this->patch("/v2/projects/{$this->getProjectId()}/entitlements/{$entitlementId}", [
            'display_name' => $displayName,
        ]);
    }

    public function createProduct(
        string $storeIdentifier,
        string $appId,
        string $title,
        string $displayName,
        ?string $duration,
    ): array {
        $body = [
            'store_identifier' => $storeIdentifier,
            'app_id' => $appId,
            'type' => 'subscription',
            'title' => $title,
            'display_name' => $displayName,
        ];

        if ($duration) {
            $body['subscription'] = ['duration' => $duration];
        }

        return $this->post("/v2/projects/{$this->getProjectId()}/products", $body);
    }

    public function updateProduct(string $productId, string $title, string $displayName): array
    {
        return $this->patch("/v2/projects/{$this->getProjectId()}/products/{$productId}", [
            'title' => $title,
            'display_name' => $displayName,
        ]);
    }

    public function attachProductToEntitlement(string $entitlementId, array $productIds): array
    {
        return $this->post(
            "/v2/projects/{$this->getProjectId()}/entitlements/{$entitlementId}/actions/attach_products",
            ['product_ids' => array_values($productIds)],
        );
    }

    public function findEntitlementByLookupKey(string $lookupKey): ?array
    {
        foreach ($this->listAll("/v2/projects/{$this->getProjectId()}/entitlements") as $item) {
            if (($item['lookup_key'] ?? null) === $lookupKey) {
                return $item;
            }
        }

        return null;
    }

    public function findOfferingByLookupKey(string $lookupKey): ?array
    {
        foreach ($this->listAll("/v2/projects/{$this->getProjectId()}/offerings") as $item) {
            if (($item['lookup_key'] ?? null) === $lookupKey) {
                return $item;
            }
        }

        return null;
    }

    public function findPackageByLookupKey(string $offeringId, string $lookupKey): ?array
    {
        foreach ($this->listAll("/v2/projects/{$this->getProjectId()}/offerings/{$offeringId}/packages") as $item) {
            if (($item['lookup_key'] ?? null) === $lookupKey) {
                return $item;
            }
        }

        return null;
    }

    public function createOffering(string $lookupKey, string $displayName): array
    {
        return $this->post("/v2/projects/{$this->getProjectId()}/offerings", [
            'lookup_key' => $lookupKey,
            'display_name' => $displayName,
        ]);
    }

    public function createPackage(string $offeringId, string $lookupKey, string $displayName, int $position = 1): array
    {
        return $this->post("/v2/projects/{$this->getProjectId()}/offerings/{$offeringId}/packages", [
            'lookup_key' => $lookupKey,
            'display_name' => $displayName,
            'position' => $position,
        ]);
    }

    /**
     * Attach one or more products to a package. Each product is associated
     * with `all` eligibility criteria so it is offered on every store.
     *
     * @param  array<int, string>  $productIds
     */
    public function attachProductsToPackage(string $packageId, array $productIds): array
    {
        $products = array_map(
            fn (string $productId): array => ['product_id' => $productId, 'eligibility_criteria' => 'all'],
            array_values($productIds),
        );

        return $this->post(
            "/v2/projects/{$this->getProjectId()}/packages/{$packageId}/actions/attach_products",
            ['products' => $products],
        );
    }

    public function findProductByStoreIdentifier(string $storeIdentifier): ?array
    {
        foreach ($this->listAll("/v2/projects/{$this->getProjectId()}/products") as $item) {
            if (($item['store_identifier'] ?? null) === $storeIdentifier) {
                return $item;
            }
        }

        return null;
    }

    public function findProductByDisplayName(string $displayName): ?array
    {
        foreach ($this->listAll("/v2/projects/{$this->getProjectId()}/products") as $item) {
            if (($item['display_name'] ?? null) === $displayName) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Iterate a RevenueCat list endpoint following `next_page` pagination,
     * returning every item across all pages.
     *
     * @return array<int, array<string, mixed>>
     */
    private function listAll(string $uri): array
    {
        $items = [];
        $next = $uri;

        do {
            if (str_starts_with($next, $this->getBaseUrl())) {
                $next = substr($next, strlen($this->getBaseUrl()));
            }

            $data = $this->get($next);
            foreach ($data['items'] ?? [] as $item) {
                $items[] = $item;
            }
            $next = $data['next_page'] ?? null;
        } while ($next);

        return $items;
    }

    /**
     * Verify a RevenueCat webhook using the official HMAC-SHA256 signature.
     *
     * RevenueCat sends the signature in the `X-RevenueCat-Webhook-Signature`
     * header using the format `t=<unix_timestamp>,v1=<hmac_sha256_hex>` where
     * the HMAC is computed over `"<timestamp>.<raw_request_body>"`.
     */
    public function verifyWebhookSignature(string $payload, string $header, int $toleranceSeconds = 300): bool
    {
        $secret = config('revenuecat.webhook_secret');

        if (! $secret || ! $header) {
            return false;
        }

        $fields = [];
        foreach (explode(',', $header) as $pair) {
            $parts = explode('=', $pair, 2);
            if (count($parts) === 2) {
                $fields[$parts[0]] = $parts[1];
            }
        }

        if (! isset($fields['t'], $fields['v1']) || ! ctype_digit($fields['t'])) {
            return false;
        }

        $signedContent = $fields['t'].'.'.$payload;
        $expected = hash_hmac('sha256', $signedContent, $secret);

        if (! hash_equals($expected, $fields['v1'])) {
            return false;
        }

        return abs(time() - (int) $fields['t']) <= $toleranceSeconds;
    }

    /**
     * Verify an in-app purchase the app reports (a boost, bought as a one-time purchase) against
     * the member's RevenueCat purchases: it must exist for this member, not be refunded, be a real
     * (not sandbox) purchase in production, and be one of the expected store products.
     *
     * One purchase has two ids the app can send: the store's (Apple transaction id, Google order id)
     * and RevenueCat's own. purchase_ids lists both, store id first, so the caller can tell that
     * either one names the same purchase.
     *
     * @param  string|list<string>|null  $expectedStoreProducts  store product identifiers that are accepted
     * @return array{valid: bool, app_user_id: string|null, product_id: string|null, environment: string|null, is_refunded: bool, purchase_ids: list<string>, error?: string}
     */
    public function verifyTransaction(string $appUserId, string $transactionId, string|array|null $expectedStoreProducts = null): array
    {
        $expected = array_values(array_filter((array) $expectedStoreProducts));

        if (! $this->isConfigured()) {
            // A store purchase that cannot be checked is never accepted on a real server.
            if (! app()->environment(['local', 'testing'])) {
                return $this->verification(false, $appUserId, null, null, 'In-app purchases are not available right now. Please try again later.');
            }

            return $this->offlineVerification($appUserId, $transactionId, $expected[0] ?? null);
        }

        try {
            $purchase = $this->findCustomerPurchase($appUserId, $transactionId);
            $storeProduct = $purchase !== null ? $this->storeIdentifierFor((string) ($purchase['product_id'] ?? '')) : null;
        } catch (\Throwable $e) {
            Log::warning('RevenueCat purchase verification failed.', ['error' => $e->getMessage()]);

            return $this->verification(false, $appUserId, null, null, 'We could not verify this purchase with the app store right now. Please try again in a few minutes.');
        }

        if ($purchase === null) {
            return $this->verification(false, $appUserId, null, null, 'This purchase was not found for your account.');
        }

        $purchaseIds = array_values(array_unique(array_filter(
            [$purchase['store_purchase_identifier'] ?? null, $purchase['id'] ?? null, $transactionId],
            fn ($id): bool => is_string($id) && $id !== '',
        )));

        $environment = strtolower((string) ($purchase['environment'] ?? 'production'));

        if (($purchase['status'] ?? null) === 'refunded') {
            return $this->verification(false, $appUserId, $storeProduct, $environment, 'This purchase was refunded.', true);
        }

        if ($environment === 'sandbox' && app()->isProduction() && ! config('revenuecat.accept_sandbox')) {
            return $this->verification(false, $appUserId, $storeProduct, $environment, 'Test purchases cannot be used here.');
        }

        if ($expected !== [] && ! in_array($storeProduct, $expected, true)) {
            return $this->verification(false, $appUserId, $storeProduct, $environment, 'This purchase is for a different boost package.');
        }

        return $this->verification(true, $appUserId, $storeProduct, $environment, purchaseIds: $purchaseIds);
    }

    /** Both the secret API key and the project are needed to call RevenueCat. */
    public function isConfigured(): bool
    {
        return $this->getApiKey() !== '' && $this->getProjectId() !== '';
    }

    /**
     * @param  list<string>  $purchaseIds
     * @return array{valid: bool, app_user_id: string|null, product_id: string|null, environment: string|null, is_refunded: bool, purchase_ids: list<string>, error?: string}
     */
    private function verification(bool $valid, ?string $appUserId, ?string $productId, ?string $environment, ?string $error = null, bool $isRefunded = false, array $purchaseIds = []): array
    {
        $result = [
            'valid' => $valid,
            'app_user_id' => $appUserId,
            'product_id' => $productId,
            'environment' => $environment,
            'is_refunded' => $isRefunded,
            'purchase_ids' => $purchaseIds,
        ];

        if ($error !== null) {
            $result['error'] = $error;
        }

        return $result;
    }

    /**
     * The member's one-time purchase whose store id (Apple transaction id, Google order id) or
     * RevenueCat id is the one given. Listing the member's own purchases also proves ownership.
     *
     * @return array<string, mixed>|null
     */
    private function findCustomerPurchase(string $appUserId, string $transactionId): ?array
    {
        $purchases = $this->listAll("/v2/projects/{$this->getProjectId()}/customers/".rawurlencode($appUserId).'/purchases?limit=100');

        foreach ($purchases as $purchase) {
            if (($purchase['store_purchase_identifier'] ?? null) === $transactionId || ($purchase['id'] ?? null) === $transactionId) {
                return $purchase;
            }
        }

        return null;
    }

    /** The App Store / Google Play identifier of a RevenueCat product (prod...). */
    private function storeIdentifierFor(string $productId): ?string
    {
        if ($productId === '') {
            return null;
        }

        return $this->getProduct($productId)['store_identifier'] ?? null;
    }

    /**
     * Local development and tests, where RevenueCat is not set up: the transaction id decides the outcome.
     *
     * @return array{valid: bool, app_user_id: string|null, product_id: string|null, environment: string|null, is_refunded: bool, purchase_ids: list<string>, error?: string}
     */
    private function offlineVerification(string $appUserId, string $transactionId, ?string $expectedStoreProduct): array
    {
        return match (true) {
            str_contains($transactionId, 'invalid'), str_contains($transactionId, 'invented') => $this->verification(false, $appUserId, null, null, 'Transaction not found in store records.'),
            str_contains($transactionId, 'refunded') => $this->verification(false, $appUserId, $expectedStoreProduct, 'sandbox', 'This transaction was refunded.', true),
            str_contains($transactionId, 'wrong_user') => $this->verification(false, 'different_user', $expectedStoreProduct, 'sandbox', 'This transaction belongs to another user.'),
            str_contains($transactionId, 'wrong_product') => $this->verification(false, $appUserId, 'wrong_prod_id', 'sandbox', 'Transaction does not match the chosen package.'),
            str_contains($transactionId, 'sandbox_in_prod') => $this->verification(false, $appUserId, $expectedStoreProduct, 'sandbox', 'Sandbox transactions cannot be used in production.'),
            default => $this->verification(true, $appUserId, $expectedStoreProduct, 'sandbox', purchaseIds: [$transactionId]),
        };
    }

    private function get(string $uri): array
    {
        return $this->request('get', $uri);
    }

    private function post(string $uri, array $data = []): array
    {
        return $this->request('post', $uri, $data);
    }

    private function patch(string $uri, array $data = []): array
    {
        return $this->request('patch', $uri, $data);
    }

    private function request(string $method, string $uri, array $data = []): array
    {
        $response = Http::withToken($this->getApiKey())
            ->acceptJson()
            ->connectTimeout(5)
            ->timeout(10)
            ->baseUrl($this->getBaseUrl())
            ->{$method}($uri, $data);

        if ($response->failed()) {
            throw new RevenueCatException(
                $response->json('message') ?? $response->body(),
                $response->status(),
            );
        }

        return $response->json();
    }
}
