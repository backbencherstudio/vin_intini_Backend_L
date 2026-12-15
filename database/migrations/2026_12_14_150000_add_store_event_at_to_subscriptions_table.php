<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the last App Store / Google Play (RevenueCat) event applied to the row was created.
     * RevenueCat retries failed deliveries and our queue may run events side by side, so an older
     * event must not undo what a newer one set (a refund, an expiry).
     */
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->timestamp('store_event_at')->nullable()->after('stripe_event_at');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropColumn('store_event_at');
        });
    }
};
