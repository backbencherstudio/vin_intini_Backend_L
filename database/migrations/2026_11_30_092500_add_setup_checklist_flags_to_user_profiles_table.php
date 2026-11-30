<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('user_profiles', function (Blueprint $table) {
            $table->boolean('setup_education_completed')->default(false)->after('notify_offers');
            $table->boolean('setup_alerts_completed')->default(false)->after('setup_education_completed');
        });

        $twoStepRolloutAt = '2026-11-29 00:00:00';

        DB::table('user_profiles')
            ->orderBy('id')
            ->chunkById(200, function ($profiles) use ($twoStepRolloutAt): void {
                $userIds = $profiles->pluck('user_id')->all();

                $usersWithEducations = DB::table('educations')
                    ->whereIn('user_id', $userIds)
                    ->pluck('user_id')
                    ->flip();

                foreach ($profiles as $profile) {
                    $hasEducationRow = isset($usersWithEducations[$profile->user_id]);
                    $hasLegacyProfileEducation = trim((string) ($profile->institution ?? '')) !== ''
                        || trim((string) ($profile->highest_degree ?? '')) !== '';

                    $educationCompleted = $hasEducationRow || $hasLegacyProfileEducation;

                    $hasCustomAlerts = ! (bool) $profile->notify_jobs
                        || ! (bool) $profile->notify_publications
                        || ! (bool) $profile->notify_residency
                        || ! (bool) $profile->notify_offers;

                    $isLegacyProfile = $hasLegacyProfileEducation
                        || ($profile->created_at !== null && (string) $profile->created_at < $twoStepRolloutAt);

                    $alertsCompleted = $isLegacyProfile || $hasCustomAlerts;

                    if ($educationCompleted || $alertsCompleted) {
                        DB::table('user_profiles')
                            ->where('id', $profile->id)
                            ->update([
                                'setup_education_completed' => $educationCompleted,
                                'setup_alerts_completed' => $alertsCompleted,
                            ]);
                    }
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('user_profiles', function (Blueprint $table) {
            $table->dropColumn(['setup_education_completed', 'setup_alerts_completed']);
        });
    }
};
