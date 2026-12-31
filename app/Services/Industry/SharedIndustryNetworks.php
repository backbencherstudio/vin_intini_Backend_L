<?php

declare(strict_types=1);

namespace App\Services\Industry;

use App\Models\IndustryProduct;
use Illuminate\Database\Eloquent\Builder;

/**
 * Industries listed once for both networks (config/industry.php).
 *
 * A shared industry's products, sections and categories live under the
 * canonical network; reads for the other network are answered from there.
 */
final class SharedIndustryNetworks
{
    /** @return list<string> */
    public static function industries(): array
    {
        return array_values((array) config('industry.shared_across_networks', []));
    }

    public static function isShared(?string $industryType): bool
    {
        return $industryType !== null && in_array($industryType, self::industries(), true);
    }

    public static function canonicalNetwork(): string
    {
        return (string) config('industry.shared_canonical_network', 'psychology');
    }

    /** The network whose sections and products answer a request for this network and industry. */
    public static function storageNetwork(string $networkType, ?string $industryType): string
    {
        return self::isShared($industryType) ? self::canonicalNetwork() : $networkType;
    }

    /**
     * Limit a product query to one network; shared-industry products belong to both.
     *
     * @param  Builder<IndustryProduct>  $query
     */
    public static function whereProductInNetwork(Builder $query, string $networkType): void
    {
        $shared = self::industries();
        if ($shared === []) {
            $query->where('network_type', $networkType);

            return;
        }

        $query->where(function (Builder $q) use ($networkType, $shared): void {
            $q->where('network_type', $networkType)->orWhereIn('industry_type', $shared);
        });
    }

    /** The network name to show for a product: both names for a shared industry. */
    public static function networkLabel(?string $networkType, ?string $industryType): ?string
    {
        if (self::isShared($industryType)) {
            return 'Psychology & Neuroscience';
        }

        return $networkType === null || $networkType === '' ? null : ucfirst($networkType);
    }

    /** Network for a boost campaign: shared products show in both networks. */
    public static function campaignNetwork(IndustryProduct $product): ?string
    {
        return self::isShared($product->industry_type) ? 'both' : $product->network_type;
    }
}
