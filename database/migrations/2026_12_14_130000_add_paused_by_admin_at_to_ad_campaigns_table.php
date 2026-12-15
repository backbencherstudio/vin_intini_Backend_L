<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('ad_campaigns', function (Blueprint $table): void {
            // Set when an admin pauses a campaign; the advertiser cannot resume it while set.
            $table->timestamp('paused_by_admin_at')->nullable()->after('paused_reminder_stage');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ad_campaigns', function (Blueprint $table): void {
            $table->dropColumn('paused_by_admin_at');
        });
    }
};
