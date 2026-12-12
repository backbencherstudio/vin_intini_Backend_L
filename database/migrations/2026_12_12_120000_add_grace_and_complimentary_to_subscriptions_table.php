<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * payment_failed_at: when a renewal payment first failed, so the member keeps access for the
     * grace period while the store retries the card.
     * granted_by / grant_note: an admin's complimentary plan (platform "complimentary"), given without payment.
     */
    public function up(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->timestamp('payment_failed_at')->nullable()->after('ends_at');
            $table->foreignId('granted_by')->nullable()->after('payment_failed_at')->constrained('users')->nullOnDelete();
            $table->string('grant_note', 500)->nullable()->after('granted_by');
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('granted_by');
            $table->dropColumn(['payment_failed_at', 'grant_note']);
        });
    }
};
