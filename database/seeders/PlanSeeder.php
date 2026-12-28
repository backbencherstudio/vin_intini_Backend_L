<?php

namespace Database\Seeders;

use App\Enums\PlanFeature;
use App\Enums\PlanType;
use App\Jobs\ProvisionPlan;
use App\Models\Plan;
use Illuminate\Database\Seeder;
use Throwable;

/**
 * The four plans members can buy, with the prices the client approved.
 *
 * Safe to run on a live database: plans are matched by name, Stripe ids already stored are kept,
 * and a plan that is no longer sold is switched off (never deleted), so members already on it
 * keep their benefits and renewals. Stripe products and prices are created with whichever Stripe
 * account is configured at the time, so run this after the live Stripe keys are in place.
 */
class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $premiumFeatures = [
            PlanFeature::BUILD_NETWORK->value,
            PlanFeature::COLLABORATION_GROUPS->value,
            PlanFeature::DIRECT_MESSAGING->value,
            PlanFeature::POSTS_ARTICLES_PHOTOS_VIDEOS->value,
            PlanFeature::PROFILE_VIEWS_INSIGHTS->value,
            PlanFeature::JOB_APPLICATIONS->value,
            PlanFeature::CONNECT_ORGANIZATIONS->value,
            PlanFeature::PRODUCT_ADVERTISEMENT->value,
        ];

        $industryFeatures = [
            PlanFeature::COMPANY_PROFILE->value,
            PlanFeature::BUILD_NETWORK->value,
            PlanFeature::COLLABORATION_GROUPS->value,
            PlanFeature::DIRECT_MESSAGING->value,
            PlanFeature::POSTS_ARTICLES_PHOTOS_VIDEOS->value,
            PlanFeature::PROFILE_VIEWS_INSIGHTS->value,
            PlanFeature::JOB_APPLICATIONS->value,
            PlanFeature::JOB_APPLICATIONS_RECEIVED->value,
            PlanFeature::CONNECT_ORGANIZATIONS->value,
            PlanFeature::PRODUCT_ADVERTISEMENT->value,
        ];

        $plans = [
            [
                'name' => 'Premium Monthly',
                'plan_type' => PlanType::PREMIUM->value,
                'short_description' => 'Unlock premium networking, collaboration, content publishing, profile insights and job application features with a monthly subscription.',
                'billing_rate' => '4.99',
                'billing_cycle' => 'monthly',
                'sort_order' => 1,
                'features' => $premiumFeatures,
                'revenuecat_store_identifier_ios' => 'mindunite_user_monthly',
                'revenuecat_store_identifier_android' => 'mindunite_sub_monthly:monthly',
            ],
            [
                'name' => 'Premium Yearly',
                'plan_type' => PlanType::PREMIUM->value,
                'short_description' => 'Enjoy all premium networking, collaboration, content publishing, and professional features with an annual subscription. When you buy an annual subscription, you will get the full 12 months for the price of 10 months as our way of thanking you.',
                'billing_rate' => '49.99',
                'billing_cycle' => 'yearly',
                'sort_order' => 2,
                'features' => $premiumFeatures,
                'revenuecat_store_identifier_ios' => 'mindunite_user_yearly',
                'revenuecat_store_identifier_android' => 'mindunite_sub_yearly:yearly',
            ],
            [
                'name' => 'Industry Pro Monthly',
                'plan_type' => PlanType::INDUSTRY->value,
                'short_description' => 'Grow your business presence, connect with professionals, collaborate with organizations and access industry-focused networking tools.',
                'billing_rate' => '19.99',
                'billing_cycle' => 'monthly',
                'sort_order' => 3,
                'features' => $industryFeatures,
                'revenuecat_store_identifier_ios' => 'mindunite_industry_sub_monthly',
                'revenuecat_store_identifier_android' => 'mindunite_industry_sub_monthly:monthly-industry',
            ],
            [
                'name' => 'Industry Pro Yearly',
                'plan_type' => PlanType::INDUSTRY->value,
                'short_description' => 'Grow your business presence, connect with professionals, collaborate with organizations, and access industry networking tools. Get 12 months of annual access for the price of 10!',
                'billing_rate' => '199.99',
                'billing_cycle' => 'yearly',
                'sort_order' => 4,
                'features' => $industryFeatures,
                'revenuecat_store_identifier_ios' => null,
                'revenuecat_store_identifier_android' => null,
            ],
        ];

        $seededIds = [];

        foreach ($plans as $attributes) {
            $plan = Plan::firstOrNew(['name' => $attributes['name']]);

            $priceChanged = $plan->exists && (
                (float) $plan->billing_rate !== (float) $attributes['billing_rate']
                || $plan->billing_cycle !== $attributes['billing_cycle']
            );

            $plan->fill([
                ...$attributes,
                'discount_percent' => 0,
                'discount_duration' => null,
                'badge_color' => '#04A1B7',
                'status' => 'active',
                'revenuecat_entitlement_identifier' => 'entlb169f505a4',
            ])->save();

            $seededIds[] = $plan->id;

            $this->provisionInStripe($plan, $priceChanged);
        }

        // Plans no longer sold disappear from the pricing page; members on them keep them.
        $retired = Plan::query()
            ->whereNotIn('id', $seededIds)
            ->where('status', 'active')
            ->update(['status' => 'inactive']);

        if ($retired > 0) {
            $this->command?->warn("Switched off {$retired} plan(s) that are no longer sold. Members on them keep their benefits.");
        }
    }

    /**
     * A plan is only offered once it has a Stripe price: create the product and price when missing,
     * and a new price (the old one stays for current members) when the amount or cycle changed.
     */
    private function provisionInStripe(Plan $plan, bool $priceChanged): void
    {
        if (app()->environment('testing') || blank(config('services.stripe.secret'))) {
            $this->command?->warn("Stripe is not configured: \"{$plan->name}\" has no Stripe price yet. Save the plan in the admin panel once the Stripe keys are set.");

            return;
        }

        if (! $priceChanged && $plan->stripe_product_id && $plan->stripe_price_id) {
            return;
        }

        try {
            ProvisionPlan::dispatchSync($plan, false, [], $priceChanged);
            $this->command?->info("\"{$plan->name}\" is ready in Stripe at \${$plan->fresh()->billing_rate}.");
        } catch (Throwable $e) {
            report($e);
            $this->command?->error("Could not set up \"{$plan->name}\" in Stripe: {$e->getMessage()}. Save the plan in the admin panel to retry.");
        }
    }
}
