<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A subscription payment pays for a period: store it as Stripe billed it, rather than guessing it
     * from the payment date, and keep the invoice id so the member can open Stripe's invoice.
     */
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            $table->string('provider_invoice_id')->nullable()->after('checkout_session_id')->index();
            $table->timestamp('period_start')->nullable()->after('paid_at');
            $table->timestamp('period_end')->nullable()->after('period_start');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropIndex(['provider_invoice_id']);
            $table->dropColumn(['provider_invoice_id', 'period_start', 'period_end']);
        });
    }
};
