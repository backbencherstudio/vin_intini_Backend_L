<?php

namespace App\Services\Billing;

use App\Enums\AdCampaignStatus;
use App\Enums\BoostTargetEntity;
use App\Models\AdCampaign;
use App\Models\BoostPackage;
use App\Models\IndustryProduct;
use App\Models\Publication;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\CampaignActivatedNotification;
use App\Services\Advertising\BoostSettingService;
use App\Services\Advertising\ProductBoostProjection;
use App\Services\Industry\SharedIndustryNetworks;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Stripe\Exception\ApiErrorException;

class ProductBoostPaymentService
{
    public function __construct(
        private readonly StripeService $stripe,
        private readonly BoostSettingService $boostSettings,
        private readonly RevenueCatService $revenueCat,
    ) {}

    /**
     * Process Stripe card payment for boosting an Industry Product.
     *
     * @param  array{
     *     boost_package_id?: int|null,
     *     custom_days?: int|null,
     *     payment_method: string,
     *     network_type?: string,
     *     placements?: array<string>
     * }  $params
     * @return array{
     *     requires_action: bool,
     *     client_secret?: string|null,
     *     payment_status: string,
     *     campaign: AdCampaign,
     *     product?: IndustryProduct|null
     * }
     *
     * @throws ValidationException|ApiErrorException
     */
    public function chargeStripeBoost(User $user, IndustryProduct|Publication $product, array $params): array
    {
        [$package, $durationDays, $amount, $priorityWeight] = $this->resolvePricingAndDuration($params);

        // A shared-industry product (config/industry.php) is boosted on both networks.
        $networkType = $product instanceof IndustryProduct
            ? SharedIndustryNetworks::campaignNetwork($product)
            : $product->network_type;
        // Where the boost shows is part of what the package is priced on: never taken from the request.
        $placements = $package ? $package->resolvedPlacements() : ($product instanceof Publication ? ['publication_feed', 'newsfeed'] : BoostPackage::DEFAULT_PLACEMENTS);
        $paymentMethodId = $params['payment_method'];
        $idempotencyKey = $params['idempotency_key'] ?? null;

        $customer = $this->stripe->getOrCreateCustomer($user);
        $this->stripe->attachPaymentMethod($paymentMethodId, $customer->id);

        $intentArgs = [
            'amountInCents' => (int) round($amount * 100),
            'currency' => 'usd',
            'customerId' => $customer->id,
            'paymentMethodId' => $paymentMethodId,
            'metadata' => [
                'flow' => 'product_boost',
                'user_id' => (string) $user->id,
                'industry_id' => (string) ($product->industry_id ?? $user->industry?->id),
                'product_id' => (string) $product->id,
                'boostable_type' => get_class($product),
                'boost_package_id' => $package ? (string) $package->id : 'custom',
                'duration_days' => (string) $durationDays,
            ],
            'confirm' => true,
            'description' => $this->paymentDescription($product, $package, $durationDays),
        ];

        if ($idempotencyKey !== null) {
            $intentArgs['idempotencyKey'] = $idempotencyKey;
        }

        $paymentIntent = $this->stripe->createPaymentIntent(...$intentArgs);

        if ($paymentIntent->status === 'requires_action') {
            return DB::transaction(function () use ($user, $product, $package, $durationDays, $amount, $networkType, $placements, $paymentIntent): array {
                $campaign = AdCampaign::create([
                    'boostable_type' => get_class($product),
                    'boostable_id' => $product->id,
                    'user_id' => $user->id,
                    'industry_id' => $product->industry_id ?? $user->industry?->id,
                    'boost_package_id' => $package?->id,
                    'ad_type' => ($product instanceof Publication) ? 'publication' : 'product',
                    'network_type' => $networkType,
                    'placements' => $placements,
                    'amount_paid' => $amount,
                    'currency' => 'USD',
                    'duration_days' => $durationDays,
                    'status' => AdCampaignStatus::PENDING,
                    'stripe_payment_intent_id' => $paymentIntent->id,
                    'payment_platform' => 'stripe',
                ]);

                Transaction::create([
                    'provider_transaction_id' => $paymentIntent->id,
                    'user_id' => $user->id,
                    'ad_campaign_id' => $campaign->id,
                    'amount' => $amount,
                    'currency' => 'usd',
                    'status' => 'pending',
                ]);

                return [
                    'requires_action' => true,
                    'client_secret' => $paymentIntent->client_secret,
                    'payment_status' => $paymentIntent->status,
                    'campaign' => $campaign,
                ];
            });
        }

        if ($paymentIntent->status !== 'succeeded') {
            throw ValidationException::withMessages([
                'payment' => ["Payment could not be processed (status: {$paymentIntent->status})."],
            ]);
        }

        $result = DB::transaction(function () use ($user, $product, $package, $durationDays, $amount, $networkType, $placements, $paymentIntent): array {
            $startsAt = $this->nextBoostStart($product);
            $endsAt = $startsAt->copy()->addDays($durationDays);

            $campaign = AdCampaign::create([
                'boostable_type' => get_class($product),
                'boostable_id' => $product->id,
                'user_id' => $user->id,
                'industry_id' => $product->industry_id ?? $user->industry?->id,
                'boost_package_id' => $package?->id,
                'ad_type' => ($product instanceof Publication) ? 'publication' : 'product',
                'network_type' => $networkType,
                'placements' => $placements,
                'amount_paid' => $amount,
                'currency' => 'USD',
                'duration_days' => $durationDays,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'status' => AdCampaignStatus::ACTIVE,
                'stripe_payment_intent_id' => $paymentIntent->id,
                'payment_platform' => 'stripe',
            ]);

            if ($product instanceof IndustryProduct) {
                ProductBoostProjection::projectFor($product);
            } elseif ($product instanceof Publication) {
                ProductBoostProjection::projectForPublication($product);
            }

            Transaction::create([
                'provider_transaction_id' => $paymentIntent->id,
                'user_id' => $user->id,
                'ad_campaign_id' => $campaign->id,
                'amount' => $amount,
                'currency' => 'usd',
                'card_brand' => data_get($paymentIntent, 'payment_method.card.brand'),
                'card_last4' => data_get($paymentIntent, 'payment_method.card.last4'),
                'status' => 'succeeded',
                'paid_at' => now(),
            ]);

            return [
                'requires_action' => false,
                'client_secret' => null,
                'payment_status' => 'succeeded',
                'campaign' => $campaign->withoutRelations(),
                'product' => $this->reloadProduct($product),
            ];
        });

        $user->notify(new CampaignActivatedNotification($result['campaign']));

        return $result;
    }

    /**
     * Confirm a pending 3D-Secure Stripe payment intent for a boost campaign.
     *
     * @return array{
     *     success: bool,
     *     message: string,
     *     campaign?: AdCampaign|null,
     *     product?: IndustryProduct|Publication|null
     * }
     */
    public function confirmStripePayment(User $user, IndustryProduct|Publication $product, string $paymentIntentId): array
    {
        $campaign = AdCampaign::where('stripe_payment_intent_id', $paymentIntentId)
            ->where('boostable_type', get_class($product))
            ->where('boostable_id', $product->id)
            ->first();

        if (! $campaign) {
            return [
                'success' => false,
                'message' => 'Boost campaign not found for this payment intent.',
            ];
        }

        if ($campaign->status === AdCampaignStatus::ACTIVE) {
            return [
                'success' => true,
                'message' => 'Campaign is already active.',
                'campaign' => $campaign,
                'product' => $this->reloadProduct($product),
            ];
        }

        if ($campaign->status !== AdCampaignStatus::PENDING) {
            $status = $campaign->status instanceof \BackedEnum ? $campaign->status->value : (string) $campaign->status;

            return [
                'success' => false,
                'message' => "Campaign cannot be activated from status '{$status}'.",
            ];
        }

        $paymentIntent = $this->stripe->retrievePaymentIntent($paymentIntentId);

        if ($paymentIntent->status !== 'succeeded') {
            return [
                'success' => false,
                'message' => "Payment is not completed. Current Stripe status: {$paymentIntent->status}.",
            ];
        }

        return $this->activatePendingStripeCampaign($campaign, $paymentIntent);
    }

    /**
     * Activate a pending campaign associated with a succeeded Stripe payment intent.
     * Can be invoked from either client confirmation or the Stripe webhook handler.
     *
     * @return array{
     *     success: bool,
     *     message: string,
     *     campaign?: AdCampaign|null,
     *     product?: IndustryProduct|null
     * }
     */
    public function activatePendingStripeCampaign(AdCampaign $campaign, object|array $paymentIntent): array
    {
        return DB::transaction(function () use ($campaign, $paymentIntent): array {
            /** @var AdCampaign|null $lockedCampaign */
            $lockedCampaign = AdCampaign::where('id', $campaign->id)->lockForUpdate()->first();

            if (! $lockedCampaign) {
                return [
                    'success' => false,
                    'message' => 'Campaign not found.',
                ];
            }

            if ($lockedCampaign->status === AdCampaignStatus::ACTIVE) {
                return [
                    'success' => true,
                    'message' => 'Campaign is already active.',
                    'campaign' => $lockedCampaign->withoutRelations(),
                    'product' => $lockedCampaign->boostable,
                ];
            }

            if ($lockedCampaign->status !== AdCampaignStatus::PENDING) {
                $status = $lockedCampaign->status instanceof \BackedEnum ? $lockedCampaign->status->value : (string) $lockedCampaign->status;

                return [
                    'success' => false,
                    'message' => "Campaign cannot be activated from status '{$status}'.",
                    'campaign' => $lockedCampaign->withoutRelations(),
                ];
            }

            $product = $lockedCampaign->boostable;
            if (! $product instanceof IndustryProduct && ! $product instanceof Publication) {
                return [
                    'success' => false,
                    'message' => 'Campaign boostable target is invalid.',
                ];
            }

            $startsAt = $this->nextBoostStart($product);
            $endsAt = $startsAt->copy()->addDays($lockedCampaign->duration_days);

            $lockedCampaign->update([
                'status' => AdCampaignStatus::ACTIVE,
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
            ]);

            if ($product instanceof IndustryProduct) {
                ProductBoostProjection::projectFor($product);
            } elseif ($product instanceof Publication) {
                ProductBoostProjection::projectForPublication($product);
            }

            $intentId = is_object($paymentIntent) ? $paymentIntent->id : ($paymentIntent['id'] ?? null);
            $cardBrand = data_get($paymentIntent, 'payment_method.card.brand');
            $cardLast4 = data_get($paymentIntent, 'payment_method.card.last4');

            Transaction::recordForProvider((string) $intentId, [
                'user_id' => $lockedCampaign->user_id,
                'ad_campaign_id' => $lockedCampaign->id,
                'amount' => $lockedCampaign->amount_paid,
                'currency' => 'usd',
                'card_brand' => $cardBrand,
                'card_last4' => $cardLast4,
                'status' => 'succeeded',
                'paid_at' => now(),
            ]);

            if ($lockedCampaign->user?->email) {
                $lockedCampaign->user->notify(new CampaignActivatedNotification($lockedCampaign->withoutRelations()));
            }

            return [
                'success' => true,
                'message' => 'Payment confirmed and boost campaign activated successfully.',
                'campaign' => $lockedCampaign->withoutRelations(),
                'product' => $this->reloadProduct($product),
            ];
        });
    }

    /**
     * Activate a boost bought as an in-app purchase (App Store / Google Play, through RevenueCat),
     * for a product or a publication. The purchase is checked with RevenueCat first, and one store
     * purchase activates one boost only.
     *
     * @param  array{
     *     boost_package_id: int,
     *     revenuecat_transaction_id: string,
     *     network_type?: string,
     *     placements?: array<string>
     * }  $params
     * @return array{
     *     success: bool,
     *     message: string,
     *     campaign: AdCampaign,
     *     product: IndustryProduct|Publication
     * }
     *
     * @throws ValidationException
     */
    public function activateRevenueCatBoost(User $user, IndustryProduct|Publication $product, array $params): array
    {
        $packageId = $params['boost_package_id'] ?? null;
        $transactionId = trim((string) ($params['revenuecat_transaction_id'] ?? ''));

        if (! empty($params['custom_days'])) {
            throw ValidationException::withMessages([
                'custom_days' => ['Custom duration boosting is only available for web checkout via Stripe. Mobile app purchases must select a preset boost package.'],
            ]);
        }

        if (! $packageId || $transactionId === '') {
            throw ValidationException::withMessages([
                'package' => ['Boost package and RevenueCat transaction ID are required.'],
            ]);
        }

        // The same packages as on the website: publications are boosted with the product packages too.
        $eligibleTargets = $product instanceof Publication
            ? [BoostTargetEntity::PUBLICATION->value, BoostTargetEntity::PRODUCT->value, BoostTargetEntity::ALL->value]
            : [BoostTargetEntity::PRODUCT->value, BoostTargetEntity::ALL->value];
        $package = BoostPackage::where('status', 'active')
            ->whereIn('target_entity', $eligibleTargets)
            ->find($packageId);
        if (! $package) {
            throw ValidationException::withMessages([
                'boost_package_id' => ['The selected boost package is invalid, inactive, or not eligible for this boost.'],
            ]);
        }

        // Without its store product ids, any cheaper purchase could be passed off as this package.
        if (! $package->revenuecat_store_identifier_ios && ! $package->revenuecat_store_identifier_android) {
            throw ValidationException::withMessages([
                'boost_package_id' => ['This boost package is not available in the app yet.'],
            ]);
        }

        // Two quick requests with the same purchase must not activate two boosts.
        $lock = Cache::lock('revenuecat-boost:'.sha1($transactionId), 30);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'revenuecat_transaction_id' => ['This purchase is already being activated. Please wait a moment.'],
            ]);
        }

        try {
            return $this->activateVerifiedRevenueCatBoost($user, $product, $package, $transactionId, $params);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{success: bool, message: string, campaign: AdCampaign, product: IndustryProduct|Publication}
     *
     * @throws ValidationException
     */
    private function activateVerifiedRevenueCatBoost(User $user, IndustryProduct|Publication $product, BoostPackage $package, string $transactionId, array $params): array
    {
        // Prevent duplicate crediting of the same store transaction
        $existing = AdCampaign::where('revenuecat_transaction_id', $transactionId)->first();
        if ($existing) {
            return $this->alreadyActivatedBoost($existing, $user, $product);
        }

        // Server-side verify transaction with RevenueCat: either store's product of this package is accepted.
        $verification = $this->revenueCat->verifyTransaction(
            $this->revenueCat->appUserIdFor($user),
            $transactionId,
            array_values(array_filter([$package->revenuecat_store_identifier_ios, $package->revenuecat_store_identifier_android])),
        );
        if (! ($verification['valid'] ?? false)) {
            throw ValidationException::withMessages([
                'revenuecat_transaction_id' => [$verification['error'] ?? 'The provided transaction could not be verified with the app store.'],
            ]);
        }

        // One purchase has a store id and a RevenueCat id, and the app may send either: the boost is
        // kept under the store id (the one refunds arrive with), and neither id activates it twice.
        $purchaseIds = array_values(array_unique([...($verification['purchase_ids'] ?? []), $transactionId]));
        $purchaseId = $purchaseIds[0];

        $existing = AdCampaign::whereIn('revenuecat_transaction_id', $purchaseIds)->first();
        if ($existing) {
            return $this->alreadyActivatedBoost($existing, $user, $product);
        }

        // A shared-industry product (config/industry.php) is boosted on both networks.
        $networkType = $product instanceof IndustryProduct
            ? SharedIndustryNetworks::campaignNetwork($product)
            : $product->network_type;
        $placements = $package->resolvedPlacements();
        $durationDays = $package->duration_days;
        $amount = (float) $package->price;

        try {
            $result = DB::transaction(function () use ($user, $product, $package, $purchaseId, $durationDays, $amount, $networkType, $placements): array {
                $startsAt = $this->nextBoostStart($product);

                $campaign = AdCampaign::create([
                    'boostable_type' => $product::class,
                    'boostable_id' => $product->id,
                    'user_id' => $user->id,
                    'industry_id' => $product->industry_id ?? $user->industry?->id,
                    'boost_package_id' => $package->id,
                    'ad_type' => $product instanceof Publication ? 'publication' : 'product',
                    'network_type' => $networkType,
                    'placements' => $placements,
                    'amount_paid' => $amount,
                    'currency' => 'USD',
                    'duration_days' => $durationDays,
                    'starts_at' => $startsAt,
                    'ends_at' => $startsAt->copy()->addDays($durationDays),
                    'status' => AdCampaignStatus::ACTIVE,
                    'revenuecat_transaction_id' => $purchaseId,
                    'payment_platform' => 'revenuecat',
                ]);

                if ($product instanceof Publication) {
                    ProductBoostProjection::projectForPublication($product);
                } else {
                    ProductBoostProjection::projectFor($product);
                }

                Transaction::create([
                    'provider_transaction_id' => $purchaseId,
                    'user_id' => $user->id,
                    'ad_campaign_id' => $campaign->id,
                    'amount' => $amount,
                    'currency' => 'usd',
                    'status' => 'succeeded',
                    'paid_at' => now(),
                ]);

                return [
                    'success' => true,
                    'message' => 'Boost campaign activated successfully via mobile store purchase.',
                    'campaign' => $campaign->withoutRelations(),
                    'product' => $this->reloadProduct($product),
                ];
            });
        } catch (UniqueConstraintViolationException $exception) {
            // The same purchase was activated a moment ago under its other id (the unique index caught it).
            $existing = AdCampaign::where('revenuecat_transaction_id', $purchaseId)->first();

            if (! $existing instanceof AdCampaign) {
                throw $exception;
            }

            return $this->alreadyActivatedBoost($existing, $user, $product);
        }

        $user->notify(new CampaignActivatedNotification($result['campaign']));

        return $result;
    }

    /**
     * The answer for a store purchase that already activated a boost: the same boost again, or a
     * refusal when it was used for another account or another product.
     *
     * @return array{success: bool, message: string, campaign: AdCampaign, product: IndustryProduct|Publication}
     *
     * @throws ValidationException
     */
    private function alreadyActivatedBoost(AdCampaign $existing, User $user, IndustryProduct|Publication $product): array
    {
        if ((int) $existing->user_id !== (int) $user->id
            || (int) $existing->boostable_id !== (int) $product->id
            || $existing->boostable_type !== $product::class) {
            throw ValidationException::withMessages([
                'revenuecat_transaction_id' => ['This transaction ID is already associated with another account or target.'],
            ]);
        }

        return [
            'success' => true,
            'message' => 'This purchase has already been activated.',
            'campaign' => $existing,
            'product' => $this->reloadProduct($product),
        ];
    }

    /**
     * When a new boost starts. One bought while another boost of the same item still runs is
     * queued behind it, so the two never cover the same days: pausing or refunding the earlier
     * boost then cannot leave its days covered by the later one.
     */
    private function nextBoostStart(IndustryProduct|Publication $product): Carbon
    {
        $lastEnd = AdCampaign::query()
            ->where('boostable_type', $product::class)
            ->where('boostable_id', $product->id)
            ->where('status', AdCampaignStatus::ACTIVE)
            ->where('ends_at', '>', now())
            ->max('ends_at');

        return $lastEnd ? Carbon::parse($lastEnd) : now();
    }

    /**
     * Resolve pricing and duration from preset package or custom slider days.
     *
     * @param  array{
     *     boost_package_id?: int|null,
     *     custom_days?: int|null
     * }  $params
     * @return array{0: BoostPackage|null, 1: int, 2: float, 3: int}
     *
     * @throws ValidationException
     */
    public function resolvePricingAndDuration(array $params): array
    {
        if (! empty($params['boost_package_id'])) {
            $package = BoostPackage::where('status', 'active')
                ->whereIn('target_entity', [BoostTargetEntity::PRODUCT->value, BoostTargetEntity::ALL->value])
                ->find($params['boost_package_id']);
            if (! $package) {
                throw ValidationException::withMessages([
                    'boost_package_id' => ['The selected boost package is invalid, inactive, or not eligible for products.'],
                ]);
            }

            return [
                $package,
                (int) $package->duration_days,
                (float) $package->price,
                (int) $package->priority_weight,
            ];
        }

        if (! empty($params['custom_days'])) {
            $customDays = (int) $params['custom_days'];
            $sliderConfig = $this->boostSettings->getSliderConfig();

            if (! ($sliderConfig['enabled'] ?? true)) {
                throw ValidationException::withMessages([
                    'custom_days' => ['Custom duration boosting is currently disabled. Please select a preset boost package.'],
                ]);
            }

            $minDays = (int) ($sliderConfig['min_days'] ?? 3);
            $maxDays = (int) ($sliderConfig['max_days'] ?? 60);
            $dailyRate = (float) ($sliderConfig['daily_rate'] ?? 3.00);

            if ($customDays < $minDays || $customDays > $maxDays) {
                throw ValidationException::withMessages([
                    'custom_days' => ["Custom duration must be between {$minDays} and {$maxDays} days."],
                ]);
            }

            $amount = round($customDays * $dailyRate, 2);

            return [
                null,
                $customDays,
                $amount,
                1,
            ];
        }

        throw ValidationException::withMessages([
            'package' => ['Please select a boost package or specify custom duration days.'],
        ]);
    }

    /**
     * Build an Order Summary payload including product name and estimated impressions.
     *
     * @return array<string, mixed>
     */
    public function buildOrderSummary(IndustryProduct|Publication $product, ?BoostPackage $package, int $durationDays, float $amount): array
    {
        $planTitle = $package instanceof BoostPackage
            ? ($package->badge ? "{$package->badge} Boosting" : "{$package->name} Boosting")
            : "Custom Boosting ({$durationDays} Days)";

        if ($package instanceof BoostPackage) {
            $trimmedImpressions = trim((string) ($package->estimated_impressions ?? ''));
            $estimatedImpressions = $trimmedImpressions !== ''
                ? (preg_match('/^est\.?\s/i', $trimmedImpressions) ? $trimmedImpressions : "Est. {$trimmedImpressions}")
                : null;
        } else {
            $sliderConfig = $this->boostSettings->getSliderConfig();
            $minDaily = (int) ($sliderConfig['daily_estimated_impressions_min'] ?? 700);
            $maxDaily = (int) ($sliderConfig['daily_estimated_impressions_max'] ?? 1400);

            $minTotal = round(($durationDays * $minDaily) / 1000, 1);
            $maxTotal = round(($durationDays * $maxDaily) / 1000, 1);

            $minFormatted = ((int) $minTotal == $minTotal) ? (int) $minTotal : $minTotal;
            $maxFormatted = ((int) $maxTotal == $maxTotal) ? (int) $maxTotal : $maxTotal;

            $estimatedImpressions = "Est. {$minFormatted}k – {$maxFormatted}k Impression";
        }

        $isPublication = $product instanceof Publication;
        $id = $isPublication
            ? ($product->publication_id ?: 'PB'.$product->id)
            : ($product->product_id ?: 'PR'.$product->id);
        $name = $isPublication ? $product->title : $product->product_name;
        $image = $isPublication ? $product->attachment_url : $product->image_url;

        return [
            'product_id' => $id,
            'publication_id' => $id,
            'product_name' => $name,
            'title' => $name,
            'product_image' => $image,
            'target_type' => $isPublication ? 'publication' : 'product',
            'identifier_label' => $isPublication ? 'Publication ID' : 'Product ID',
            'plan_title' => $planTitle,
            'duration_days' => $durationDays,
            'duration_text' => "{$durationDays} Days",
            'estimated_impressions' => $estimatedImpressions,
            'subtotal' => $amount,
            'subtotal_formatted' => '$'.number_format($amount, 2),
            'vat' => 0.00,
            'vat_formatted' => '$0.00',
            'total' => $amount,
            'total_formatted' => '$'.number_format($amount, 2),
            'currency' => 'USD',
        ];
    }

    /**
     * Safely reload relations without querying undefined product-only relations on publications.
     */
    /**
     * What the payment is for, as it reads in the Stripe dashboard,
     * e.g. "Product boost: Starter Boost, 7 days (Acme Scanner)".
     */
    protected function paymentDescription(IndustryProduct|Publication $product, ?BoostPackage $package, int $durationDays): string
    {
        $kind = $product instanceof Publication ? 'Publication boost' : 'Product boost';
        $name = $product instanceof Publication ? $product->title : $product->product_name;
        $days = $durationDays.' '.Str::plural('day', $durationDays);
        $plan = $package ? "{$package->name}, {$days}" : "Custom, {$days}";

        return Str::limit(filled($name) ? "{$kind}: {$plan} ({$name})" : "{$kind}: {$plan}", 500);
    }

    protected function reloadProduct(IndustryProduct|Publication $product): IndustryProduct|Publication
    {
        if ($product instanceof Publication) {
            return $product->fresh(['creator', 'industry']);
        }

        return $product->fresh(['creator', 'industry', 'section', 'category']);
    }
}
