<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per payment. Our checkout and Stripe's invoice.paid webhook can record the same
     * payment at the same moment; with this index only one row gets in and the other writer
     * updates it (Transaction::recordForProvider).
     *
     * Before this index, that race could leave two rows for one payment. Rows are not merged here
     * (they are payment records): the migration stops and lists the ids so they can be checked
     * and the extra row removed by hand. Rows without a provider id (NULL) never clash.
     */
    public function up(): void
    {
        $duplicates = DB::table('transactions')
            ->whereNotNull('provider_transaction_id')
            ->groupBy('provider_transaction_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('provider_transaction_id');

        if ($duplicates->isNotEmpty()) {
            throw new RuntimeException('Some payments are recorded twice, so provider_transaction_id cannot be made unique. Remove the extra rows first: '.$duplicates->implode(', '));
        }

        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropIndex(['provider_transaction_id']);
            $table->unique('provider_transaction_id');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropUnique(['provider_transaction_id']);
            $table->index('provider_transaction_id');
        });
    }
};
