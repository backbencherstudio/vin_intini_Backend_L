<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per viewer, per profile, per day: repeat visits on the same day only bump the counter.
     */
    public function up(): void
    {
        Schema::create('user_profile_views', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('viewer_id')->constrained('users')->cascadeOnDelete();
            $table->date('viewed_on');
            $table->unsignedInteger('view_count')->default(1);
            $table->timestamp('last_viewed_at');
            // How the viewer chose to appear (Settings > Privacy > Profile viewing options),
            // captured at the visit so changing the setting later never unmasks a past view.
            $table->string('viewer_mode', 20)->default('full');
            $table->string('viewer_headline')->nullable();
            $table->timestamps();

            $table->unique(['profile_user_id', 'viewer_id', 'viewed_on']);
            $table->index(['profile_user_id', 'last_viewed_at']);
            $table->index('viewer_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_profile_views');
    }
};
