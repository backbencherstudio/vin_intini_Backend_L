<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One store purchase activates one boost. The code already looked for the purchase before
     * activating it (behind a lock), so the same id cannot have been stored twice; the check below
     * stops the migration with the ids if it ever was, instead of changing payment records here.
     * Stripe-paid boosts have no RevenueCat id (NULL), and NULLs never clash in a unique index.
     */
    public function up(): void
    {
        $duplicates = DB::table('ad_campaigns')
            ->whereNotNull('revenuecat_transaction_id')
            ->groupBy('revenuecat_transaction_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('revenuecat_transaction_id');

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException('Boosts share a store purchase id, so it cannot be made unique. Resolve these first: '.$duplicates->implode(', '));
        }

        Schema::table('ad_campaigns', function (Blueprint $table): void {
            $table->dropIndex(['revenuecat_transaction_id']);
            $table->unique('revenuecat_transaction_id');
        });
    }

    public function down(): void
    {
        Schema::table('ad_campaigns', function (Blueprint $table): void {
            $table->dropUnique(['revenuecat_transaction_id']);
            $table->index('revenuecat_transaction_id');
        });
    }
};
