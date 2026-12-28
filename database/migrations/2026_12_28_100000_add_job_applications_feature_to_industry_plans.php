<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Industry Pro members can now apply to jobs (client decision, 2026-12-28), so the Industry
 * plans list "Job Applications (Submit CV/Resume)" as included. Only adds the feature to the
 * plans' feature lists: nothing else changes, and running it twice changes nothing more.
 */
return new class extends Migration
{
    private const FEATURE = 'job_applications';

    public function up(): void
    {
        $this->each(function (array $features): array {
            return in_array(self::FEATURE, $features, true) ? $features : [...$features, self::FEATURE];
        });
    }

    public function down(): void
    {
        $this->each(fn (array $features): array => array_values(array_diff($features, [self::FEATURE])));
    }

    /**
     * @param  callable(array<int, string>): array<int, string>  $change
     */
    private function each(callable $change): void
    {
        DB::table('plans')->where('plan_type', 'industry')->orderBy('id')->get(['id', 'features'])
            ->each(function (object $plan) use ($change): void {
                $features = json_decode((string) $plan->features, true);
                $features = is_array($features) ? $features : [];
                $changed = $change($features);

                if ($changed !== $features) {
                    DB::table('plans')->where('id', $plan->id)->update(['features' => json_encode($changed)]);
                }
            });

        // The home page's plan list is cached; a query update fires no model event.
        Cache::forget('public_plans:v1');
    }
};
