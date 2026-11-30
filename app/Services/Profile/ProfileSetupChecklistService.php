<?php

declare(strict_types=1);

namespace App\Services\Profile;

use App\Models\User;

class ProfileSetupChecklistService
{
    /**
     * Derive the profile setup checklist completion state from persisted database records.
     *
     * @return array<string, int|bool>
     */
    public function resolveForUser(User $user): array
    {
        $user->loadMissing(['profile', 'educations']);

        $interests = array_values(array_filter(
            $user->profile?->interests ?? [],
            static fn ($item): bool => filled($item),
        ));

        $hasEducation = (bool) ($user->profile?->setup_education_completed ?? false)
            && $user->educations->isNotEmpty();
        $hasInterests = count($interests) > 0;
        $hasPhoto = filled($user->profile_image);
        $hasBio = trim((string) ($user->profile?->about ?? '')) !== '';
        $hasProfileEssentials = $hasPhoto && $hasBio;
        $hasAlertsReviewed = (bool) ($user->profile?->setup_alerts_completed ?? false);

        $totalSteps = 4;
        $completedCount = count(array_filter([
            $hasEducation,
            $hasInterests,
            $hasProfileEssentials,
            $hasAlertsReviewed,
        ]));

        return [
            'has_education' => $hasEducation,
            'has_interests' => $hasInterests,
            'has_photo' => $hasPhoto,
            'has_bio' => $hasBio,
            'has_profile_essentials' => $hasProfileEssentials,
            'has_alerts_reviewed' => $hasAlertsReviewed,
            'completed_count' => $completedCount,
            'total_steps' => $totalSteps,
            'progress_percent' => (int) round(($completedCount / $totalSteps) * 100),
            'is_completed' => $completedCount === $totalSteps,
        ];
    }
}
