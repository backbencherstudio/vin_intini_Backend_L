<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AdCampaign;
use App\Models\IndustryCategory;
use App\Models\IndustryProduct;
use App\Models\IndustrySections;
use App\Services\Industry\SharedIndustryNetworks;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Moves products of a shared industry (config/industry.php) under the canonical network.
 *
 * A product stored on the other network is matched to the canonical section and
 * category of the same name; products without a match are listed and left alone.
 * Boost campaigns of shared products are set to run on both networks.
 *
 * Every value it changes is first written to a backup file, and --restore=<file>
 * puts those values back. Safe to run more than once.
 */
class MergeSharedIndustryNetworks extends Command
{
    protected $signature = 'industry:merge-shared-networks
        {--dry-run : Show what would change without saving anything}
        {--restore= : Put back the values saved in this backup file (path inside storage/app/private)}';

    protected $description = 'Move shared-industry products (e.g. psychotropics) under one network, with a backup';

    private const BACKUP_DIR = 'industry-network-merge';

    public function handle(): int
    {
        if ($this->option('restore')) {
            return $this->restore((string) $this->option('restore'));
        }

        $shared = SharedIndustryNetworks::industries();
        if ($shared === []) {
            $this->info('No industry is shared across networks (config/industry.php). Nothing to do.');

            return self::SUCCESS;
        }

        $canonical = SharedIndustryNetworks::canonicalNetwork();
        $dryRun = (bool) $this->option('dry-run');

        $products = IndustryProduct::query()
            ->whereIn('industry_type', $shared)
            ->where('network_type', '!=', $canonical)
            ->with(['section:id,name', 'category:id,category_name'])
            ->orderBy('id')
            ->get();

        $moves = [];
        $skipped = [];

        foreach ($products as $product) {
            $sectionName = $product->section?->name;
            $target = $sectionName === null ? null : IndustrySections::query()
                ->where('network_type', $canonical)
                ->where('industry_type', $product->industry_type)
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($sectionName))])
                ->first();

            if ($target === null) {
                $skipped[] = [$product->id, $product->product_name, "no {$canonical} section named \"{$sectionName}\""];

                continue;
            }

            $categoryName = $product->category?->category_name;
            $targetCategory = $categoryName === null ? null : IndustryCategory::query()
                ->where('section_id', $target->id)
                ->whereRaw('LOWER(TRIM(category_name)) = ?', [mb_strtolower(trim($categoryName))])
                ->first();

            if ($targetCategory === null) {
                $skipped[] = [$product->id, $product->product_name, "no category \"{$categoryName}\" in {$canonical} section #{$target->id}"];

                continue;
            }

            $moves[] = [
                'product' => $product,
                'section_id' => $target->id,
                'category_id' => $targetCategory->id,
            ];
        }

        $campaigns = AdCampaign::query()
            ->where('boostable_type', (new IndustryProduct)->getMorphClass())
            ->whereIn('boostable_id', IndustryProduct::query()->whereIn('industry_type', $shared)->select('id'))
            ->where(fn ($q) => $q->whereNull('network_type')->orWhere('network_type', '!=', 'both'))
            ->orderBy('id')
            ->get(['id', 'boostable_id', 'network_type', 'status']);

        $this->table(
            ['Product', 'Name', 'Network', 'Section → ', 'Category →'],
            array_map(fn (array $move): array => [
                $move['product']->id,
                $move['product']->product_name,
                "{$move['product']->network_type} → {$canonical}",
                "#{$move['product']->section_id} → #{$move['section_id']}",
                "#{$move['product']->category_id} → #{$move['category_id']}",
            ], $moves)
        );

        foreach ($skipped as [$id, $name, $reason]) {
            $this->warn("Skipped product #{$id} {$name}: {$reason}");
        }

        $this->line(sprintf('%d boost campaign(s) of shared products will run on both networks.', $campaigns->count()));

        if ($dryRun) {
            $this->info(sprintf('Dry run: %d product(s) would move, %d skipped. Nothing saved.', count($moves), count($skipped)));

            return self::SUCCESS;
        }

        if ($moves === [] && $campaigns->isEmpty()) {
            $this->info('Nothing to change.');

            return self::SUCCESS;
        }

        $backupPath = self::BACKUP_DIR.'/merge-'.now()->format('Ymd-His').'.json';
        Storage::disk('local')->put($backupPath, (string) json_encode([
            'created_at' => now()->toIso8601String(),
            'products' => array_map(fn (array $move): array => [
                'id' => $move['product']->id,
                'network_type' => $move['product']->network_type,
                'section_id' => $move['product']->section_id,
                'category_id' => $move['product']->category_id,
            ], $moves),
            'campaigns' => $campaigns->map(fn (AdCampaign $campaign): array => [
                'id' => $campaign->id,
                'network_type' => $campaign->network_type,
            ])->values()->all(),
        ], JSON_PRETTY_PRINT));

        DB::transaction(function () use ($moves, $campaigns, $canonical): void {
            foreach ($moves as $move) {
                IndustryProduct::query()->whereKey($move['product']->id)->update([
                    'network_type' => $canonical,
                    'section_id' => $move['section_id'],
                    'category_id' => $move['category_id'],
                ]);
            }

            AdCampaign::query()->whereKey($campaigns->pluck('id'))->update(['network_type' => 'both']);
        });

        $this->info(sprintf(
            'Moved %d product(s), %d skipped, %d campaign(s) set to both networks. Backup: storage/app/private/%s',
            count($moves),
            count($skipped),
            $campaigns->count(),
            $backupPath
        ));
        $this->line("Undo with: php artisan industry:merge-shared-networks --restore={$backupPath}");

        return self::SUCCESS;
    }

    private function restore(string $path): int
    {
        $disk = Storage::disk('local');
        if (! $disk->exists($path)) {
            $this->error("Backup not found: storage/app/private/{$path}");

            return self::FAILURE;
        }

        /** @var array{products?: list<array<string, mixed>>, campaigns?: list<array<string, mixed>>}|null $backup */
        $backup = json_decode((string) $disk->get($path), true);
        if (! is_array($backup)) {
            $this->error('The backup file is not valid JSON.');

            return self::FAILURE;
        }

        $products = $backup['products'] ?? [];
        $campaigns = $backup['campaigns'] ?? [];

        DB::transaction(function () use ($products, $campaigns): void {
            foreach ($products as $row) {
                IndustryProduct::query()->whereKey($row['id'])->update([
                    'network_type' => $row['network_type'],
                    'section_id' => $row['section_id'],
                    'category_id' => $row['category_id'],
                ]);
            }

            foreach ($campaigns as $row) {
                AdCampaign::query()->whereKey($row['id'])->update(['network_type' => $row['network_type']]);
            }
        });

        $this->info(sprintf('Restored %d product(s) and %d campaign(s) from storage/app/private/%s', count($products), count($campaigns), $path));

        return self::SUCCESS;
    }
}
