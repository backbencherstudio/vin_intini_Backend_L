<?php

namespace Database\Seeders;

use App\Enums\BoostTargetEntity;
use App\Models\BoostPackage;
use Illuminate\Database\Seeder;

class BoostPackageSeeder extends Seeder
{
    /**
     * The three product boost packages with the prices the client approved. Matched by id, so
     * running it again updates them in place; campaigns already bought keep the price they paid.
     */
    public function run(): void
    {
        $defaultPlacements = BoostPackage::DEFAULT_PLACEMENTS;
        $defaultFeatures = [
            'Dual Placement: Product Feed + Main Newsfeed',
            'Featured "Sponsored" Badge Ribbon',
            'Fair-Play Exposure Rotation (Never Buried)',
            'Real-Time Verified Views & Click Analytics',
        ];

        $packages = [
            [
                'id' => 1,
                'name' => 'Starter Boost',
                'target_entity' => BoostTargetEntity::PRODUCT->value,
                'placements' => $defaultPlacements,
                'duration_days' => 7,
                'price' => 2.99,
                'estimated_impressions' => null,
                'badge' => 'Starter Tier',
                'promotion_highlight' => '7 Days Active Promotion',
                'description' => 'Essential front-row visibility to jumpstart product discovery.',
                'features' => $defaultFeatures,
                'priority_weight' => 1,
                'sort_order' => 1,
                'status' => 'active',
                'revenuecat_store_identifier_ios' => 'boost_product_7d',
                'revenuecat_store_identifier_android' => 'boost_product_7d_gp',
                'revenuecat_entitlement_identifier' => 'product_boost_7d',
            ],
            [
                'id' => 2,
                'name' => 'Growth Boost',
                'target_entity' => BoostTargetEntity::PRODUCT->value,
                'placements' => $defaultPlacements,
                'duration_days' => 14,
                'price' => 4.99,
                'estimated_impressions' => null,
                'badge' => 'Most Popular Plan (Save 12.48%)',
                'promotion_highlight' => '14 Days Extended Multi-Channel Reach',
                'description' => 'Multi-channel promotion across marketplace & main newsfeed.',
                'features' => $defaultFeatures,
                'priority_weight' => 2,
                'sort_order' => 2,
                'status' => 'active',
                'revenuecat_store_identifier_ios' => 'boost_product_14d',
                'revenuecat_store_identifier_android' => 'boost_product_14d_gp',
                'revenuecat_entitlement_identifier' => 'product_boost_14d',
            ],
            [
                'id' => 3,
                'name' => 'Best Value Boost',
                'target_entity' => BoostTargetEntity::PRODUCT->value,
                'placements' => $defaultPlacements,
                'duration_days' => 30,
                'price' => 5.99,
                'estimated_impressions' => null,
                'badge' => 'Best Value (Save 18%)',
                'promotion_highlight' => '30 Days Full-Month Non-Stop',
                'description' => 'Full-month omnipresent promotion for top vendors & brands.',
                'features' => $defaultFeatures,
                'priority_weight' => 3,
                'sort_order' => 3,
                'status' => 'active',
                'revenuecat_store_identifier_ios' => 'boost_product_30d',
                'revenuecat_store_identifier_android' => 'boost_product_30d_gp',
                'revenuecat_entitlement_identifier' => 'product_boost_30d',
            ],
        ];

        foreach ($packages as $package) {
            BoostPackage::updateOrCreate(
                ['id' => $package['id']],
                $package
            );
        }
    }
}
