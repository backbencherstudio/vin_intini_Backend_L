<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * How a member appears when they view someone's profile, like LinkedIn's profile viewing options:
     * full (name and headline), semi_private (headline only) or private (anonymous).
     */
    public function up(): void
    {
        Schema::table('user_profiles', function (Blueprint $table) {
            $table->string('profile_viewing_mode', 20)->default('full')->after('privacy_profile_visibility');
        });
    }

    public function down(): void
    {
        Schema::table('user_profiles', function (Blueprint $table) {
            $table->dropColumn('profile_viewing_mode');
        });
    }
};
