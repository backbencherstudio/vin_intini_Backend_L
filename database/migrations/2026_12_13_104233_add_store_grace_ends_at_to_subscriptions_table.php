<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * store_grace_ends_at: the grace period the App Store or Google Play gives after a failed
     * renewal. The app keeps the plan until then, so the website must too.
     */
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->timestamp('store_grace_ends_at')->nullable()->after('payment_failed_at');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropColumn('store_grace_ends_at');
        });
    }
};
