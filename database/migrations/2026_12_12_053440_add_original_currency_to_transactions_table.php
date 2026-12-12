<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Revenue is reported in USD. App store purchases are made in the buyer's local currency, so keep
 * that price alongside: `amount` / `currency` hold the reporting amount, `original_*` what was charged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->decimal('original_amount', 12, 2)->nullable()->after('currency');
            $table->string('original_currency', 3)->nullable()->after('original_amount');
        });

        // Rows recorded before this change hold the local price in `amount`. Their USD value is unknown,
        // so keep it visible as the original price; they stay out of USD revenue totals.
        DB::table('transactions')
            ->whereRaw('LOWER(currency) <> ?', ['usd'])
            ->update([
                'original_amount' => DB::raw('amount'),
                'original_currency' => DB::raw('LOWER(currency)'),
            ]);
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn(['original_amount', 'original_currency']);
        });
    }
};
