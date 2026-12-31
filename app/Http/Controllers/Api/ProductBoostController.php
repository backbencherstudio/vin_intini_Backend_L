<?php

namespace App\Http\Controllers\Api;

use App\Enums\AdCampaignStatus;
use App\Enums\BoostTargetEntity;
use App\Enums\OtpType;
use App\Enums\PlanType;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdCampaignResource;
use App\Http\Resources\BoostPackageResource;
use App\Http\Resources\IndustryProductResource;
use App\Models\AdCampaign;
use App\Models\AdClick;
use App\Models\AdImpression;
use App\Models\BoostPackage;
use App\Models\IndustryProduct;
use App\Models\Otp;
use App\Models\Publication;
use App\Models\User;
use App\Notifications\BoostOtpNotification;
use App\Services\Advertising\BoostSettingService;
use App\Services\Advertising\ProductBoostProjection;
use App\Services\Billing\ProductBoostPaymentService;
use App\Services\Industry\AdCampaignInsightsService;
use App\Services\Industry\SharedIndustryNetworks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Stripe\Exception\ApiErrorException;

class ProductBoostController extends Controller
{
    public function __construct(
        private readonly ProductBoostPaymentService $boostPaymentService,
        private readonly BoostSettingService $boostSettings,
    ) {}

    /**
     * Get active boost packages and custom slider configuration for advertisers.
     */
    public function packages(Request $request): JsonResponse
    {
        $target = $request->input('target_entity', 'product');

        $packages = BoostPackage::query()
            ->where('status', 'active')
            ->whereIn('target_entity', [$target, BoostTargetEntity::ALL->value])
            ->orderBy('sort_order')
            ->orderBy('duration_days')
            ->orderBy('price')
            ->get();

        $customSliderConfig = $this->boostSettings->getSliderConfig();

        return response()->json([
            'success' => true,
            'data' => [
                'stripe_public_key' => config('services.stripe.key'),
                'preset_packages' => BoostPackageResource::collection($packages),
                'custom_slider' => $customSliderConfig,
            ],
        ], 200);
    }

    /**
     * Preview order summary for boosting an Industry Product (Screen 3 checkout).
     */
    public function orderSummary(Request $request, int|string $id): JsonResponse
    {
        $product = IndustryProduct::findOrFail($id);
        $user = $request->user();

        if (($authError = $this->authorizeProductAction($user, $product)) instanceof JsonResponse) {
            return $authError;
        }

        if (($rejectedError = $this->ensureProductNotRejected($product)) instanceof JsonResponse) {
            return $rejectedError;
        }

        if (($planError = $this->ensureBoostPlan($user)) instanceof JsonResponse) {
            return $planError;
        }

        $validated = $request->validate([
            'boost_package_id' => ['nullable', 'integer', 'exists:boost_packages,id'],
            'custom_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        if (empty($validated['boost_package_id']) && empty($validated['custom_days'])) {
            $defaultPackage = BoostPackage::where('status', 'active')->orderBy('price')->first();
            $validated['boost_package_id'] = $defaultPackage?->id;
        }

        [$package, $durationDays, $amount] = $this->boostPaymentService->resolvePricingAndDuration($validated);
        $orderSummary = $this->boostPaymentService->buildOrderSummary($product, $package, $durationDays, $amount);

        return response()->json([
            'success' => true,
            'message' => 'Order summary calculated successfully.',
            'data' => [
                'product' => [
                    'id' => $product->id,
                    'product_id' => $product->product_id,
                    'product_name' => $product->product_name,
                    'slug' => $product->slug,
                    'image_url' => $product->image_url,
                ],
                'order_summary' => $orderSummary,
            ],
        ], 200);
    }

    /**
     * Send email verification OTP before charging boost payment (identical to Subscription flow).
     */
    public function sendOtp(Request $request, int|string $id): JsonResponse
    {
        $validated = $request->validate([
            'checkout_type' => ['nullable', 'string', 'in:stripe,revenuecat'],
            'boost_package_id' => ['nullable', 'integer', 'exists:boost_packages,id'],
            'custom_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $checkoutType = $validated['checkout_type'] ?? 'stripe';

        if ($checkoutType === 'revenuecat') {
            return response()->json([
                'success' => false,
                'message' => 'This boost package is purchased in the app store via RevenueCat. Complete the purchase in the app and your boost will activate automatically.',
            ], 422);
        }

        if (! empty($validated['custom_days']) && empty($validated['boost_package_id'])) {
            $sliderConfig = $this->boostSettings->getSliderConfig();
            if (! ($sliderConfig['enabled'] ?? true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Custom duration boosting is currently disabled. Please select a preset boost package.',
                ], 422);
            }
        }

        $product = IndustryProduct::findOrFail($id);
        $user = $request->user();

        if (($authError = $this->authorizeProductAction($user, $product)) instanceof JsonResponse) {
            return $authError;
        }

        if (($rejectedError = $this->ensureProductNotRejected($product)) instanceof JsonResponse) {
            return $rejectedError;
        }

        if (($planError = $this->ensureBoostPlan($user)) instanceof JsonResponse) {
            return $planError;
        }

        $orderSummary = null;
        if (! empty($validated['boost_package_id']) || ! empty($validated['custom_days'])) {
            try {
                [$package, $durationDays, $amount] = $this->boostPaymentService->resolvePricingAndDuration($validated);
                $orderSummary = $this->boostPaymentService->buildOrderSummary($product, $package, $durationDays, $amount);
            } catch (\Throwable) {
                // Ignore pricing resolution error for OTP dispatch
            }
        }

        return $this->sendOtpToUser($user, $product, $orderSummary);
    }

    /**
     * Resend verification OTP for boost payment.
     */
    public function resendOtp(Request $request, int|string $id): JsonResponse
    {
        return $this->sendOtp($request, $id);
    }

    /**
     * Purchase a boost for an Industry Product.
     * Supports both Web (Stripe Elements in-modal card payment with email OTP) and Mobile (RevenueCat IAP).
     */
    public function purchase(Request $request, int|string $id): JsonResponse
    {
        // One boost payment at a time per member: a double tap must not charge the card twice.
        $lock = Cache::lock('boost-purchase:'.$request->user()->id, 120);

        if (! $lock->get()) {
            return response()->json([
                'success' => false,
                'message' => 'Your boost payment is already being processed. Please wait a moment.',
            ], 409);
        }

        try {
            return $this->processPurchase($request, $id);
        } finally {
            $lock->release();
        }
    }

    private function processPurchase(Request $request, int|string $id): JsonResponse
    {
        $request->merge([
            'checkout_type' => $request->input('checkout_type', 'stripe'),
        ]);

        $validated = $request->validate([
            'checkout_type' => ['required', 'string', 'in:stripe,revenuecat'],
            'boost_package_id' => ['required_if:checkout_type,revenuecat', 'nullable', 'integer', 'exists:boost_packages,id'],
            'custom_days' => ['prohibited_if:checkout_type,revenuecat', 'nullable', 'integer', 'min:1', 'max:365'],
            'otp' => ['required_if:checkout_type,stripe', 'nullable', 'digits:4'],
            'payment_method' => ['required_if:checkout_type,stripe', 'string'],
            'revenuecat_transaction_id' => ['required_if:checkout_type,revenuecat', 'string'],
            'network_type' => ['nullable', 'string', 'in:psychology,neuroscience'],
            'placements' => ['nullable', 'array'],
            'placements.*' => ['string'],
        ], [
            'custom_days.prohibited_if' => 'Custom duration boosting is only available for web checkout via Stripe. Mobile app purchases must select a preset boost package.',
            'boost_package_id.required_if' => 'Please select a preset boost package for mobile app purchases.',
        ]);

        $product = IndustryProduct::findOrFail($id);
        $user = $request->user();

        if (($authError = $this->authorizeProductAction($user, $product)) instanceof JsonResponse) {
            return $authError;
        }

        if (($rejectedError = $this->ensureProductNotRejected($product)) instanceof JsonResponse) {
            return $rejectedError;
        }

        if (($planError = $this->ensureBoostPlan($user)) instanceof JsonResponse) {
            return $planError;
        }

        try {
            if ($validated['checkout_type'] === 'revenuecat') {
                $result = $this->boostPaymentService->activateRevenueCatBoost($user, $product, $validated);

                return response()->json([
                    'success' => true,
                    'message' => $result['message'],
                    'data' => [
                        'campaign' => $result['campaign'],
                        'product' => new IndustryProductResource($result['product']),
                    ],
                ], 201);
            }

            // Web Stripe flow: verify OTP first (same as SubscriptionController)
            if (! $this->verifyOtp($user, (string) ($validated['otp'] ?? ''))) {
                return $this->invalidOtpResponse($user);
            }

            // Stripe Elements direct card payment
            $result = $this->boostPaymentService->chargeStripeBoost($user, $product, $validated);

            // Clean up used OTP
            Otp::where('user_id', $user->id)->where('type', OtpType::BOOST->value)->delete();

            if ($result['requires_action']) {
                return response()->json([
                    'success' => true,
                    'message' => 'Additional authentication is required to complete your payment.',
                    'data' => [
                        'requires_action' => true,
                        'payment_intent_client_secret' => $result['client_secret'],
                        'payment_status' => $result['payment_status'],
                        'campaign_id' => $result['campaign']->id,
                    ],
                ], 200);
            }

            return response()->json([
                'success' => true,
                'message' => 'Product boosted successfully! Your campaign is now live.',
                'data' => [
                    'requires_action' => false,
                    'campaign' => $result['campaign'],
                    'product' => new IndustryProductResource($result['product']),
                ],
            ], 201);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
                'errors' => $e->errors(),
            ], 422);
        } catch (ApiErrorException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Stripe payment error: '.$e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to process boost payment. Please try again.',
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * Confirm a 3D-Secure Stripe payment intent after client-side modal completion.
     */
    public function confirmPayment(Request $request, int|string $id): JsonResponse
    {
        $validated = $request->validate([
            'payment_intent_id' => ['required', 'string'],
        ]);

        $product = IndustryProduct::findOrFail($id);
        $user = $request->user();

        if (($authError = $this->authorizeProductAction($user, $product)) instanceof JsonResponse) {
            return $authError;
        }

        if (($rejectedError = $this->ensureProductNotRejected($product)) instanceof JsonResponse) {
            return $rejectedError;
        }

        try {
            $result = $this->boostPaymentService->confirmStripePayment($user, $product, $validated['payment_intent_id']);

            if (! $result['success']) {
                return response()->json([
                    'success' => false,
                    'message' => $result['message'],
                ], 422);
            }

            return response()->json([
                'success' => true,
                'message' => $result['message'],
                'data' => [
                    'campaign' => $result['campaign'],
                    'product' => new IndustryProductResource($result['product']),
                ],
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to confirm boost payment.',
                'debug' => app()->environment('local') ? $e->getMessage() : null,
            ], 500);
        }
    }

    /**
     * List all campaigns and performance metrics for a specific product.
     */
    public function campaigns(Request $request, int|string $id): JsonResponse
    {
        $product = IndustryProduct::findOrFail($id);
        $user = $request->user();

        if (($authError = $this->authorizeProductAction($user, $product)) instanceof JsonResponse) {
            return $authError;
        }

        $campaigns = $product->campaigns()
            ->with('boostPackage')
            ->latest('id')
            ->get();

        $metrics = [
            'total_campaigns' => $campaigns->count(),
            'active_campaigns' => $campaigns->where('status', 'active')->count(),
            'total_impressions' => (int) $campaigns->sum('total_impressions'),
            'total_clicks' => (int) $campaigns->sum('total_clicks'),
            'total_spend' => (float) $campaigns->sum('amount_paid'),
            'current_is_boosted' => $product->isBoosted(),
            'boost_expires_at' => $product->boost_expires_at?->toIso8601String(),
        ];

        return response()->json([
            'success' => true,
            'data' => [
                'metrics' => $metrics,
                'campaigns' => AdCampaignResource::collection($campaigns),
            ],
        ], 200);
    }

    /**
     * List all ad campaigns belonging to the authenticated industry user across all products.
     */
    public function myCampaigns(Request $request): JsonResponse
    {
        $user = auth('api')->user() ?? $request->user();
        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $industryId = $user->industry?->id ?? $user->company_id;

        // Auto-complete any overdue active campaigns so Active Ads & Expired Ads stay accurate in real time
        $overdueCampaigns = AdCampaign::query()
            ->where('status', AdCampaignStatus::ACTIVE->value)
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', now())
            ->when($industryId, function ($q) use ($industryId, $user): void {
                $q->where(function ($sub) use ($industryId, $user): void {
                    $sub->where('industry_id', $industryId)
                        ->orWhere('user_id', $user->id);
                });
            }, function ($q) use ($user): void {
                $q->where('user_id', $user->id);
            })
            ->with('boostable')
            ->get();

        foreach ($overdueCampaigns as $overdueCampaign) {
            $overdueCampaign->update(['status' => AdCampaignStatus::COMPLETED]);
            if ($overdueCampaign->boostable instanceof IndustryProduct) {
                ProductBoostProjection::projectFor($overdueCampaign->boostable);
            } elseif ($overdueCampaign->boostable instanceof Publication) {
                ProductBoostProjection::projectForPublication($overdueCampaign->boostable);
            }
        }

        $query = AdCampaign::query()
            ->with(['boostPackage', 'boostable'])
            ->latest('id');

        if ($industryId) {
            $query->where(function ($q) use ($industryId, $user): void {
                $q->where('industry_id', $industryId)
                    ->orWhere('user_id', $user->id);
            });
        } else {
            $query->where('user_id', $user->id);
        }

        if ($status = $request->query('status')) {
            if ($status !== 'all') {
                $query->where('status', $status);
            }
        }

        if ($request->filled('ad_type')) {
            $adType = strtolower(trim((string) $request->query('ad_type')));
            if ($adType === 'product') {
                $query->where(function ($q): void {
                    $q->where('ad_type', 'product')
                        ->orWhere('boostable_type', IndustryProduct::class);
                });
            } elseif ($adType === 'publication') {
                $query->where(function ($q): void {
                    $q->where('ad_type', 'publication')
                        ->orWhere('boostable_type', Publication::class);
                });
            }
        }

        if ($request->filled('network_type')) {
            $network = strtolower(trim((string) $request->query('network_type')));
            if (in_array($network, ['psychology', 'neuroscience'], true)) {
                $query->where(function ($q) use ($network): void {
                    $q->where('network_type', $network)
                        ->orWhere(function ($sub) use ($network): void {
                            $sub->where(function ($nullOrBoth): void {
                                $nullOrBoth->whereNull('network_type')
                                    ->orWhere('network_type', 'both');
                            })->whereHasMorph(
                                'boostable',
                                [IndustryProduct::class, Publication::class],
                                // Shared-industry products (config/industry.php) belong to both networks.
                                fn ($sq, string $type) => $type === IndustryProduct::class
                                    ? SharedIndustryNetworks::whereProductInNetwork($sq, $network)
                                    : $sq->where('network_type', $network)
                            );
                        });
                });
            }
        }

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search): void {
                $q->whereHasMorph('boostable', [IndustryProduct::class], function ($sq) use ($search): void {
                    $sq->where('product_name', 'like', "%{$search}%");
                })->orWhereHasMorph('boostable', [Publication::class], function ($sq) use ($search): void {
                    $sq->where('title', 'like', "%{$search}%");
                });
            });
        }

        $campaigns = $query->paginate((int) $request->query('per_page', 15));

        // Base overview metrics across all industry campaigns
        $baseQuery = AdCampaign::query();
        if ($industryId) {
            $baseQuery->where(function ($q) use ($industryId, $user): void {
                $q->where('industry_id', $industryId)
                    ->orWhere('user_id', $user->id);
            });
        } else {
            $baseQuery->where('user_id', $user->id);
        }

        $allCampaigns = $baseQuery->get();
        $totalImpressions = (int) $allCampaigns->sum('total_impressions');
        $totalClicks = (int) $allCampaigns->sum('total_clicks');
        $avgCtr = $totalImpressions > 0 ? round(($totalClicks / $totalImpressions) * 100, 2) : 0.0;

        $startOfCurrentMonth = now()->startOfMonth();
        $endOfCurrentMonth = now()->endOfMonth();
        $startOfLastMonth = $startOfCurrentMonth->copy()->subMonthNoOverflow()->startOfMonth();
        $endOfLastMonth = $startOfLastMonth->copy()->endOfMonth();

        $campaignIds = $allCampaigns->pluck('id');
        $completedThisMonth = $allCampaigns
            ->where('status', AdCampaignStatus::COMPLETED->value)
            ->filter(fn ($c) => $c->ends_at && $c->ends_at->between($startOfCurrentMonth, $endOfCurrentMonth))
            ->count();
        $completedLastMonth = $allCampaigns
            ->where('status', AdCampaignStatus::COMPLETED->value)
            ->filter(fn ($c) => $c->ends_at && $c->ends_at->between($startOfLastMonth, $endOfLastMonth))
            ->count();

        $impressionsThisMonth = AdImpression::whereIn('ad_campaign_id', $campaignIds)
            ->whereBetween('created_at', [$startOfCurrentMonth, $endOfCurrentMonth])
            ->count();
        $impressionsLastMonth = AdImpression::whereIn('ad_campaign_id', $campaignIds)
            ->whereBetween('created_at', [$startOfLastMonth, $endOfLastMonth])
            ->count();

        $clicksThisMonth = AdClick::whereIn('ad_campaign_id', $campaignIds)
            ->whereBetween('created_at', [$startOfCurrentMonth, $endOfCurrentMonth])
            ->count();
        $clicksLastMonth = AdClick::whereIn('ad_campaign_id', $campaignIds)
            ->whereBetween('created_at', [$startOfLastMonth, $endOfLastMonth])
            ->count();

        $formatGrowth = static function (float $current, float $previous): array {
            $pct = $previous === 0.0
                ? ($current > 0 ? 100.0 : 0.0)
                : round((($current - $previous) / $previous) * 100, 1);

            return [
                'percentage' => abs($pct),
                'badge' => sprintf('%s%s%%', $pct >= 0 ? '+' : '-', abs($pct)),
                'is_positive' => $pct >= 0,
            ];
        };

        $metrics = [
            'total_campaigns' => $allCampaigns->count(),
            'active_campaigns' => $allCampaigns->where('status', AdCampaignStatus::ACTIVE->value)->count(),
            'paused_campaigns' => $allCampaigns->where('status', AdCampaignStatus::PAUSED->value)->count(),
            'completed_campaigns' => $allCampaigns->where('status', AdCampaignStatus::COMPLETED->value)->count(),
            'total_impressions' => $totalImpressions,
            'total_clicks' => $totalClicks,
            'average_ctr' => $avgCtr,
            'total_spend' => (float) $allCampaigns->sum('amount_paid'),
            'total_spend_formatted' => '$'.number_format((float) $allCampaigns->sum('amount_paid'), 2),
            'completed_growth' => $formatGrowth($completedThisMonth, $completedLastMonth),
            'impressions_growth' => $formatGrowth($impressionsThisMonth, $impressionsLastMonth),
            'clicks_growth' => $formatGrowth($clicksThisMonth, $clicksLastMonth),
        ];

        return response()->json([
            'success' => true,
            'data' => [
                'metrics' => $metrics,
                'campaigns' => AdCampaignResource::collection($campaigns)->response()->getData(true),
            ],
        ], 200);
    }

    /**
     * Pause an active boost campaign and freeze remaining time.
     */
    public function pauseCampaign(Request $request, int|string $id): JsonResponse
    {
        $campaign = AdCampaign::findOrFail($id);
        $user = $request->user();

        if (($authError = $this->authorizeCampaignAction($user, $campaign)) instanceof JsonResponse) {
            return $authError;
        }

        if (! $campaign->pause()) {
            return response()->json([
                'success' => false,
                'message' => 'Only active campaigns can be paused.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Campaign paused successfully. Remaining time has been frozen.',
            'data' => [
                'campaign' => new AdCampaignResource($campaign->fresh()),
            ],
        ], 200);
    }

    /**
     * Resume a paused boost campaign and extend expiration date by the exact paused duration.
     */
    public function resumeCampaign(Request $request, int|string $id): JsonResponse
    {
        $campaign = AdCampaign::findOrFail($id);
        $user = $request->user();

        if (($authError = $this->authorizeCampaignAction($user, $campaign)) instanceof JsonResponse) {
            return $authError;
        }

        $isAdmin = method_exists($user, 'hasRole') && ($user->hasRole('admin') || $user->hasRole('super-admin'));
        if ($campaign->paused_by_admin_at !== null && ! $isAdmin) {
            return response()->json([
                'success' => false,
                'message' => 'This campaign was paused by an administrator and can only be resumed by the MindUnite team. Please contact support.',
            ], 403);
        }

        if (! $campaign->resume()) {
            return response()->json([
                'success' => false,
                'message' => 'Only paused campaigns can be resumed.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Campaign resumed successfully. Expiration date extended by paused duration.',
            'data' => [
                'campaign' => new AdCampaignResource($campaign->fresh()),
            ],
        ], 200);
    }

    /**
     * How one boost has done: day by day, where it was shown, reach and cost, for its owner.
     */
    public function campaignInsights(Request $request, int|string $id, AdCampaignInsightsService $insights): JsonResponse
    {
        $campaign = AdCampaign::with(['boostPackage', 'boostable'])->find($id);
        if (! $campaign) {
            return response()->json(['success' => false, 'message' => 'Campaign not found.'], 404);
        }

        if (($authError = $this->authorizeCampaignAction($request->user(), $campaign)) instanceof JsonResponse) {
            return $authError;
        }

        return response()->json([
            'success' => true,
            'message' => 'Campaign insights retrieved successfully.',
            'data' => [
                'campaign' => new AdCampaignResource($campaign),
                ...$insights->for($campaign),
            ],
        ]);
    }

    /**
     * Check if user is authorized to manage a specific campaign.
     */
    private function authorizeCampaignAction(User $user, AdCampaign $campaign): ?JsonResponse
    {
        if (method_exists($user, 'hasRole') && ($user->hasRole('admin') || $user->hasRole('super-admin'))) {
            return null;
        }

        if ($campaign->user_id && $campaign->user_id === $user->id) {
            return null;
        }

        if ($user->industry && $user->industry->id === $campaign->industry_id) {
            return null;
        }

        return response()->json([
            'success' => false,
            'message' => 'You are not authorized to manage this campaign.',
        ], 403);
    }

    /**
     * Send 4-digit OTP to user's email.
     *
     * @param  array<string, mixed>|null  $orderSummary
     */
    private function sendOtpToUser(User $user, ?IndustryProduct $product = null, ?array $orderSummary = null): JsonResponse
    {
        $otpRecord = Otp::where('user_id', $user->id)
            ->where('type', OtpType::BOOST->value)
            ->latest('id')
            ->first();

        // 60-second resend cooldown for user-friendly countdown timer
        if ($otpRecord && $otpRecord->updated_at && $otpRecord->updated_at->addSeconds(60)->isFuture()) {
            $wait = max(1, (int) ceil(now()->diffInSeconds($otpRecord->updated_at->addSeconds(60))));

            return response()->json([
                'success' => false,
                'message' => "Please wait {$wait} seconds before requesting a new OTP.",
                'data' => [
                    'retry_after' => $wait,
                ],
            ], 429);
        }

        $otp = random_int(1000, 9999);

        Otp::updateOrCreate(
            ['user_id' => $user->id, 'type' => OtpType::BOOST->value],
            ['otp' => $otp, 'expires_at' => now()->addMinutes(3), 'verified_at' => null],
        );

        $productTitle = $product instanceof IndustryProduct ? $product->product_name : null;
        $user->notify(new BoostOtpNotification($otp, $productTitle, 'product'));

        $data = [
            'email' => $user->email,
            'requires_verification' => true,
            'cooldown_seconds' => 60,
        ];

        if ($product instanceof IndustryProduct) {
            $data['product'] = [
                'id' => $product->id,
                'product_id' => $product->product_id,
                'product_name' => $product->product_name,
                'slug' => $product->slug,
                'image_url' => $product->image_url,
            ];
        }

        if ($orderSummary) {
            $data['order_summary'] = $orderSummary;
        }

        if (app()->environment('local')) {
            $data['debug_otp'] = (string) $otp;
        }

        return response()->json([
            'success' => true,
            'message' => 'OTP sent to your email. Submit the request again with the OTP and payment method to complete the boost.',
            'data' => $data,
        ], 200);
    }

    /**
     * Verify if the provided OTP matches and is not expired.
     */
    private function verifyOtp(User $user, string $otp): bool
    {
        $otpRecord = Otp::where('user_id', $user->id)
            ->where('type', OtpType::BOOST->value)
            ->first();

        if (! $otpRecord || (string) $otpRecord->otp !== $otp) {
            return false;
        }

        return $otpRecord->expires_at && ! now()->greaterThan($otpRecord->expires_at);
    }

    /**
     * Standard invalid/expired OTP response matching SubscriptionController.
     */
    private function invalidOtpResponse(User $user): JsonResponse
    {
        $otpRecord = Otp::where('user_id', $user->id)
            ->where('type', OtpType::BOOST->value)
            ->first();
        $expired = $otpRecord && $otpRecord->expires_at && now()->greaterThan($otpRecord->expires_at);

        return response()->json([
            'success' => false,
            'message' => $expired ? 'OTP expired. Please request a new one.' : 'Invalid OTP.',
            'data' => ['can_resend_otp' => $expired],
        ], 400);
    }

    /**
     * Check if user is authorized to perform advertising actions on this product.
     */
    private function authorizeProductAction(User $user, IndustryProduct $product): ?JsonResponse
    {
        if (method_exists($user, 'hasRole') && ($user->hasRole('admin') || $user->hasRole('super-admin'))) {
            return null;
        }

        if ($product->creator_id && $product->creator_id === $user->id) {
            return null;
        }

        if ($user->industry && $user->industry->id === $product->industry_id) {
            return null;
        }

        return response()->json([
            'success' => false,
            'message' => 'You are not authorized to boost this product.',
        ], 403);
    }

    /**
     * Boosting a product is an Industry Pro feature (client rule, Dec 2026): the product stays live
     * after the plan ends, but promoting it needs the plan. A boost already paid for runs its course.
     */
    private function ensureBoostPlan(User $user): ?JsonResponse
    {
        if ($user->hasRole('admin') || $user->hasRole('super-admin') || $user->hasActiveSubscription(PlanType::INDUSTRY)) {
            return null;
        }

        return response()->json([
            'success' => false,
            'code' => 'plan_required',
            'message' => 'Boosting a product needs an active Industry Pro plan.',
        ], 403);
    }

    private function ensureProductNotRejected(IndustryProduct $product): ?JsonResponse
    {
        if (! $product->isRejected()) {
            return null;
        }

        $reasonSuffix = $product->rejection_reason ? " Reason: {$product->rejection_reason}" : '';

        return response()->json([
            'success' => false,
            'message' => "This product was rejected by Admin and cannot be boosted.{$reasonSuffix}",
            'rejection_reason' => $product->rejection_reason,
        ], 422);
    }

    /**
     * Batch log verified IAB viewable impressions from client viewport detection.
     */
    public function recordImpressions(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'campaign_ids' => ['required', 'array', 'min:1'],
            'campaign_ids.*' => ['integer', 'exists:ad_campaigns,id'],
            'placement' => ['nullable', 'string', 'max:50'],
        ]);

        $user = auth('api')->user() ?? $request->user();
        $placement = $validated['placement'] ?? 'newsfeed';
        $ip = $request->ip();
        $today = today();

        $campaigns = AdCampaign::whereIn('id', $validated['campaign_ids'])
            ->where('status', AdCampaignStatus::ACTIVE)
            ->with(['boostable', 'industry'])
            ->get();

        $userIdentifier = $user ? 'user_'.$user->id : 'ip_'.($ip ?: 'unknown');
        $count = 0;
        $debouncedCount = 0;

        foreach ($campaigns as $campaign) {
            // Anti-fraud self-impression guard: Ignore impression if user is the product creator, industry creator, or campaign owner
            $isOwner = $user && (
                (int) $user->id === (int) $campaign->user_id
                || (int) $user->id === (int) ($campaign->industry?->created_by ?? 0)
                || (int) $user->id === (int) ($campaign->boostable?->creator_id ?? 0)
                || ($user->industry && (int) $user->industry->id === (int) $campaign->industry_id)
                || ($campaign->boostable instanceof IndustryProduct && $campaign->boostable->isOwnedBy($user))
                || ($campaign->boostable instanceof Publication && (int) $campaign->boostable->creator_id === (int) $user->id)
            );

            if ($isOwner && ! app()->environment('local')) {
                // Track owner preview views in cache for daily frequency capping without inflating paid impressions
                $ownerDateKey = "owner_feed_preview_views_{$campaign->id}_{$user->id}_".today()->toDateString();
                if (! Cache::has($ownerDateKey)) {
                    Cache::put($ownerDateKey, 1, now()->endOfDay());
                } else {
                    Cache::increment($ownerDateKey);
                }

                $debouncedCount++;

                continue;
            }

            // Anti-spam impression debounce: 30-second cooldown per user/IP per campaign
            $throttleKey = "ad_impression_throttle_{$campaign->id}_{$userIdentifier}";
            $isFirstImpression = Cache::add($throttleKey, true, now()->addSeconds(30));

            if (! $isFirstImpression) {
                $debouncedCount++;

                continue;
            }

            AdImpression::create([
                'ad_campaign_id' => $campaign->id,
                'boostable_type' => $campaign->boostable_type,
                'boostable_id' => $campaign->boostable_id,
                'user_id' => $user?->id,
                'placement' => $placement,
                'ip_address' => $ip,
                'viewed_date' => $today,
            ]);

            $campaign->increment('total_impressions');

            if ($campaign->boostable && method_exists($campaign->boostable, 'increment')) {
                $campaign->boostable->increment('impressions_count');
            }

            $count++;
        }

        return response()->json([
            'success' => true,
            'message' => $count > 0 ? 'Impressions recorded successfully.' : 'Impressions processed (debounced).',
            'recorded_count' => $count,
            'debounced_count' => $debouncedCount,
        ]);
    }

    /**
     * Record a verified click on an ad campaign or product and return destination details.
     */
    public function recordClick(Request $request, int|string $id): JsonResponse
    {
        $campaign = is_numeric($id) ? AdCampaign::with(['boostable', 'industry'])->find((int) $id) : null;
        $product = null;

        if (! $campaign) {
            $raw = trim((string) $id);
            $product = IndustryProduct::with(['creator', 'industry', 'activeCampaign', 'campaigns'])
                ->where(function ($q) use ($raw): void {
                    $q->where('product_id', $raw)
                        ->orWhere('slug', $raw);
                    if (ctype_digit($raw)) {
                        $q->orWhere('id', (int) $raw);
                    }
                })
                ->first();

            if ($product) {
                $campaign = $product->activeCampaign()->with(['boostable', 'industry'])->first()
                    ?? $product->campaigns()->where('status', AdCampaignStatus::ACTIVE)->latest('id')->first();
            } else {
                $publication = Publication::with(['creator', 'industry', 'adCampaigns'])
                    ->where(function ($q) use ($raw): void {
                        $q->where('publication_id', $raw)
                            ->orWhere('slug', $raw);
                        if (ctype_digit($raw)) {
                            $q->orWhere('id', (int) $raw);
                        }
                    })
                    ->first();

                if ($publication) {
                    $campaign = $publication->adCampaigns()
                        ->where('status', AdCampaignStatus::ACTIVE)
                        ->latest('id')
                        ->first();
                }
            }
        }

        if (! $campaign && ! $product) {
            return response()->json([
                'success' => false,
                'message' => 'Ad campaign not found.',
            ], 404);
        }

        if ($campaign) {
            if (! $campaign->boostable) {
                return response()->json([
                    'success' => false,
                    'message' => 'The target of this ad campaign is no longer available.',
                ], 404);
            }

            if ($campaign->status !== AdCampaignStatus::ACTIVE || ($campaign->ends_at !== null && $campaign->ends_at->isPast())) {
                $dest = method_exists($campaign->boostable, 'getAdDestinationUrl')
                    ? $campaign->boostable->getAdDestinationUrl()
                    : ($campaign->boostable?->product_url ?? null);

                return response()->json([
                    'success' => false,
                    'message' => 'This ad campaign is not currently active.',
                    'data' => [
                        'ad_campaign_id' => $campaign->id,
                        'status' => $campaign->status->value,
                        'destination_url' => $dest,
                    ],
                ], 400);
            }
        }

        $user = auth('api')->user() ?? $request->user();
        $placement = $request->input('placement', 'newsfeed');
        $ip = $request->ip();
        $cooldown = 30; // 30-second cooldown protection per user/IP

        // Organic product without an active ad campaign
        if (! $campaign && $product) {
            $isOwner = $user && (
                $product->isOwnedBy($user)
                || (int) $user->id === (int) $product->creator_id
                || (int) $user->id === (int) ($product->industry?->created_by ?? 0)
                || ($user->industry && (int) $user->industry->id === (int) $product->industry_id)
            );

            $userIdentifier = $user ? 'user_'.$user->id : 'ip_'.($ip ?: 'unknown');
            $productThrottleKey = "product_click_throttle_{$product->id}_{$userIdentifier}";
            $isFirstClick = ! $isOwner && Cache::add($productThrottleKey, true, now()->addSeconds($cooldown));

            if ($isFirstClick) {
                $product->increment('clicks_count');
                if (method_exists($product, 'recordView')) {
                    $product->recordView($user, $ip);
                }
            }

            return response()->json([
                'success' => true,
                'message' => $isFirstClick ? 'Click recorded successfully.' : 'Click processed (debounced).',
                'debounced' => ! $isFirstClick,
                'data' => [
                    'product_id' => $product->product_id,
                    'destination_url' => $product->product_url,
                    'clicks_count' => (int) $product->fresh()->clicks_count,
                    'views_count' => (int) $product->fresh()->views_count,
                ],
            ]);
        }

        $destinationUrl = ($campaign->boostable && method_exists($campaign->boostable, 'getAdDestinationUrl'))
            ? $campaign->boostable->getAdDestinationUrl()
            : ($campaign->boostable?->product_url ?? $campaign->boostable?->website_url ?? $campaign->boostable?->attachment_url ?? null);

        // Anti-fraud self-click guard: Do not count clicks if user is the product creator, industry creator, or campaign owner
        $isOwner = $user && (
            (int) $user->id === (int) $campaign->user_id
            || (int) $user->id === (int) ($campaign->industry?->created_by ?? 0)
            || (int) $user->id === (int) ($campaign->boostable?->creator_id ?? 0)
            || ($user->industry && (int) $user->industry->id === (int) $campaign->industry_id)
            || ($campaign->boostable instanceof IndustryProduct && $campaign->boostable->isOwnedBy($user))
            || ($campaign->boostable instanceof Publication && (int) $campaign->boostable->creator_id === (int) $user->id)
        );

        if ($isOwner && ! app()->environment('local')) {
            $freshBoostable = $campaign->boostable?->fresh();

            return response()->json([
                'success' => true,
                'message' => 'Click processed (debounced).',
                'debounced' => true,
                'data' => [
                    'ad_campaign_id' => $campaign->id,
                    'total_clicks' => (int) $campaign->total_clicks,
                    'destination_url' => $destinationUrl,
                    'clicks_count' => (int) ($freshBoostable?->clicks_count ?? 0),
                    'views_count' => (int) ($freshBoostable?->views_count ?? 0),
                ],
            ]);
        }

        // Anti-spam click debounce: 30-second cooldown per user/IP per campaign (2s in local)
        $userIdentifier = $user ? 'user_'.$user->id : 'ip_'.($ip ?: 'unknown');
        $clickThrottleKey = "ad_click_throttle_{$campaign->id}_{$userIdentifier}";
        $isFirstClick = Cache::add($clickThrottleKey, true, now()->addSeconds($cooldown));

        if ($isFirstClick) {
            AdClick::create([
                'ad_campaign_id' => $campaign->id,
                'boostable_type' => $campaign->boostable_type,
                'boostable_id' => $campaign->boostable_id,
                'user_id' => $user?->id,
                'placement' => $placement,
                'ip_address' => $ip,
            ]);

            $campaign->increment('total_clicks');

            if ($campaign->boostable && method_exists($campaign->boostable, 'increment')) {
                $productThrottleKey = "product_click_throttle_{$campaign->boostable->id}_{$userIdentifier}";
                Cache::put($productThrottleKey, true, now()->addSeconds($cooldown));

                $campaign->boostable->increment('clicks_count');

                // Count ad click as a product view as well
                if (method_exists($campaign->boostable, 'recordView')) {
                    $campaign->boostable->recordView($user, $ip);
                }
            }
        }

        $freshBoostable = $campaign->boostable?->fresh();

        return response()->json([
            'success' => true,
            'message' => $isFirstClick ? 'Click recorded successfully.' : 'Click processed (debounced).',
            'debounced' => ! $isFirstClick,
            'data' => [
                'ad_campaign_id' => $campaign->id,
                'total_clicks' => $campaign->fresh()->total_clicks,
                'destination_url' => $destinationUrl,
                'clicks_count' => (int) ($freshBoostable?->clicks_count ?? 0),
                'views_count' => (int) ($freshBoostable?->views_count ?? 0),
            ],
        ]);
    }
}
