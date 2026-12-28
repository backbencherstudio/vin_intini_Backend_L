<?php

namespace App\Http\Controllers\Admin\Api;

use App\Enums\PlanFeature;
use App\Enums\PlanType;
use App\Http\Controllers\Controller;
use App\Http\Resources\PlanResource;
use App\Jobs\ProvisionPlan;
use App\Models\Plan;
use App\Services\Billing\StripeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Stripe\Exception\ApiErrorException;

class PlanController extends Controller
{
    public function __construct(
        private readonly StripeService $stripe,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $billingCycle = $request->input('billing_cycle');
        $planType = $request->input('plan_type', $request->input('type'));

        $plans = Plan::query()
            ->when($billingCycle, function ($query, $billingCycle): void {
                $query->where('billing_cycle', $billingCycle);
            })
            ->when($planType, function ($query, $planType): void {
                $query->where('plan_type', strtolower(trim((string) $planType)));
            })
            ->withCount('subscriptions')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return response()->json(['success' => true, 'data' => PlanResource::collection($plans)], 200);
    }

    public function show(Plan $plan): JsonResponse
    {
        $plan->loadCount('subscriptions');

        return response()->json(['success' => true, 'data' => new PlanResource($plan)], 200);
    }

    public function features(): JsonResponse
    {
        $features = collect(PlanFeature::cases())->map(fn (PlanFeature $f): array => [
            'value' => $f->value,
            'label' => PlanFeature::labels()[$f->value],
            'plan_types' => $f->planTypes(),
        ]);

        return response()->json(['success' => true, 'data' => $features], 200);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'short_description' => ['nullable', 'string', 'max:1000'],
            'billing_rate' => ['required', 'numeric', 'min:0'],
            'billing_cycle' => ['required', Rule::in(['monthly', 'yearly'])],
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'discount_duration' => ['nullable', 'date'],
            'badge_color' => ['nullable', 'string', 'max:50'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
            'plan_type' => ['required', Rule::in(PlanType::values())],
            'features' => ['required', 'array'],
            'features.*' => ['required', Rule::in(PlanFeature::values())],
            'revenuecat_store_identifier_ios' => ['nullable', 'string', 'max:255'],
            'revenuecat_store_identifier_android' => ['nullable', 'string', 'max:255'],
            'revenuecat_entitlement_identifier' => ['nullable', 'string', 'max:255'],
        ]);

        $plan = DB::transaction(fn () => Plan::create([
            'name' => $validated['name'],
            'short_description' => $validated['short_description'] ?? null,
            'billing_rate' => $validated['billing_rate'],
            'billing_cycle' => $validated['billing_cycle'],
            'discount_percent' => $validated['discount_percent'] ?? null,
            'discount_duration' => $validated['discount_duration'] ?? null,
            'badge_color' => $validated['badge_color'] ?? null,
            'status' => $validated['status'],
            'sort_order' => ((int) Plan::max('sort_order')) + 1,
            'plan_type' => $validated['plan_type'],
            'features' => $validated['features'],
            'revenuecat_store_identifier_ios' => $validated['revenuecat_store_identifier_ios'] ?? null,
            'revenuecat_store_identifier_android' => $validated['revenuecat_store_identifier_android'] ?? null,
            'revenuecat_entitlement_identifier' => $validated['revenuecat_entitlement_identifier'] ?? null,
        ]));

        ProvisionPlan::dispatch($plan);

        return response()->json(['success' => true, 'data' => new PlanResource($plan->fresh())], 201);
    }

    public function update(Request $request, Plan $plan): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'short_description' => ['nullable', 'string', 'max:1000'],
            'billing_rate' => ['sometimes', 'required', 'numeric', 'min:0'],
            'billing_cycle' => ['sometimes', 'required', Rule::in(['monthly', 'yearly'])],
            'discount_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'discount_duration' => ['nullable', 'date'],
            'badge_color' => ['nullable', 'string', 'max:50'],
            'status' => ['sometimes', 'required', Rule::in(['active', 'inactive'])],
            'plan_type' => ['sometimes', 'required', Rule::in(PlanType::values())],
            'features' => ['sometimes', 'required', 'array'],
            'features.*' => ['required_with:features', Rule::in(PlanFeature::values())],
            'revenuecat_store_identifier_ios' => ['sometimes', 'nullable', 'string', 'max:255'],
            'revenuecat_store_identifier_android' => ['sometimes', 'nullable', 'string', 'max:255'],
            'revenuecat_entitlement_identifier' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $data = [];

        $updateProduct = false;
        $productData = [];

        if (array_key_exists('name', $validated) || array_key_exists('short_description', $validated)) {
            $updateProduct = true;
            if (array_key_exists('name', $validated)) {
                $productData['name'] = $validated['name'];
            }
            if (array_key_exists('short_description', $validated)) {
                $productData['description'] = $validated['short_description'];
            }
        }

        $recreatePrice = (array_key_exists('billing_rate', $validated) && (float) $validated['billing_rate'] !== (float) $plan->billing_rate)
            || (array_key_exists('billing_cycle', $validated) && $validated['billing_cycle'] !== $plan->billing_cycle);

        $fillableFields = [
            'name',
            'short_description',
            'billing_rate',
            'billing_cycle',
            'discount_percent',
            'discount_duration',
            'badge_color',
            'status',
            'plan_type',
            'features',
            'revenuecat_store_identifier_ios',
            'revenuecat_store_identifier_android',
            'revenuecat_entitlement_identifier',
        ];

        foreach ($fillableFields as $field) {
            if (array_key_exists($field, $validated)) {
                $data[$field] = $validated[$field];
            }
        }

        $plan->update($data);

        ProvisionPlan::dispatch($plan, $updateProduct, $productData, $recreatePrice);

        return response()->json(['success' => true, 'data' => new PlanResource($plan->fresh())], 200);
    }

    public function toggleStatus(Plan $plan): JsonResponse
    {
        $newStatus = $plan->status === 'active' ? 'inactive' : 'active';

        // Update Stripe first, so a failure leaves the plan as it was on both sides.
        // A plan sold only in the app stores has no Stripe product.
        if ($plan->stripe_product_id) {
            try {
                $this->stripe->updateProduct($plan->stripe_product_id, [
                    'active' => $newStatus === 'active',
                ]);
            } catch (ApiErrorException $e) {
                Log::warning('Plan status could not be synced to Stripe.', ['plan_id' => $plan->id, 'error' => $e->getMessage()]);

                return response()->json([
                    'success' => false,
                    'message' => 'Could not update the plan in Stripe. Please try again in a few minutes.',
                ], 422);
            }
        }

        $plan->status = $newStatus;
        $plan->save();

        return response()->json(['success' => true, 'data' => $plan], 200);
    }

    public function destroy(Plan $plan): JsonResponse
    {
        if ($plan->subscriptions()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'This plan has existing subscriber history and cannot be deleted. Please deactivate it instead to preserve invoices and analytics.',
            ], 422);
        }

        if ($plan->stripe_product_id) {
            $this->stripe->updateProduct($plan->stripe_product_id, [
                'active' => false,
            ]);
        }

        $plan->delete();

        return response()->json([
            'success' => true,
            'message' => 'Plan deleted successfully.',
        ], 200);
    }

    public function reorder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['required', 'integer', 'exists:plans,id'],
        ]);

        DB::transaction(function () use ($validated): void {
            foreach (array_values($validated['ids']) as $index => $planId) {
                Plan::whereKey($planId)->update(['sort_order' => $index + 1]);
            }
        });

        // A query update fires no model events, so the visitors' plan list is cleared here.
        Cache::forget(Plan::PUBLIC_CACHE_KEY);

        return response()->json([
            'success' => true,
            'message' => 'Plan order updated successfully.',
        ], 200);
    }
}
