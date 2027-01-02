<?php

namespace App\Services\Job;

use App\Enums\JobApplicationStatus;
use App\Models\IndustryJobApplication;
use App\Models\IndustryJobApplicationAttachment;
use App\Models\IndustryJobPost;
use App\Models\Skill;
use App\Models\User;
use App\Notifications\JobApplicationReceivedNotification;
use App\Notifications\JobApplicationStatusUpdatedNotification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class JobApplicationService
{
    public function __construct(private readonly ResumeStorage $resumes) {}

    /** The most files one application may carry (the web adds them one by one). */
    public const MAX_FILES = 10;

    /**
     * Submit an application for an industry job post with safe file handling. Every file is
     * stored as an attachment; the first one is also the application's resume_path, which
     * older clients read.
     *
     * @param  array<string, mixed>  $validated
     * @param  list<UploadedFile>  $files
     */
    public function apply(User $user, IndustryJobPost $jobPost, array $validated, array $files = []): IndustryJobApplication
    {
        /** @var list<array{file: UploadedFile, path: string}> $stored */
        $stored = [];
        foreach ($files as $file) {
            $stored[] = ['file' => $file, 'path' => $this->resumes->store($file)];
        }
        $resumePath = $stored[0]['path'] ?? null;

        try {
            $applicationId = $this->generateUniqueApplicationId((int) $jobPost->id);
            $isQuick = ($validated['application_type'] ?? 'custom') === 'quick';

            if ($isQuick) {
                $user->loadMissing(['profile.state']);

                $profileName = trim(($user->first_name ?? '').' '.($user->last_name ?? ''));
                $fullName = ! empty($profileName) ? $profileName : ($validated['full_name'] ?? $user->username);
                $aboutYourself = $user->profile?->about ?? ($validated['about_yourself'] ?? null);

                $rawSkillIds = $user->profile?->skills_id ?? [];
                if (! empty($rawSkillIds)) {
                    $numericIds = array_filter($rawSkillIds, is_numeric(...));
                    $stringSkills = array_values(array_filter($rawSkillIds, fn ($s): bool => ! is_numeric($s)));
                    $fetchedSkills = $numericIds !== []
                        ? Skill::whereIn('id', $numericIds)->pluck('name')->toArray()
                        : [];
                    $skills = array_values(array_unique(array_merge($stringSkills, $fetchedSkills)));
                } else {
                    $skills = $this->formatSkills($validated['skills'] ?? null);
                }

                $currentPosition = $validated['current_position'] ?? $user->title;
                $stateName = $user->profile?->state?->name;
                $country = $user->profile?->country;
                $profileLocation = implode(', ', array_filter([$stateName, $country])) ?: null;
                $location = $validated['location'] ?? $profileLocation;
            } else {
                $fullName = $validated['full_name'] ?? $user->username;
                $aboutYourself = $validated['about_yourself'] ?? null;
                $skills = $this->formatSkills($validated['skills'] ?? null);
                $currentPosition = $validated['current_position'] ?? null;
                $location = $validated['location'] ?? null;
            }

            $application = DB::transaction(function () use ($applicationId, $jobPost, $user, $validated, $fullName, $currentPosition, $location, $aboutYourself, $skills, $resumePath, $stored): IndustryJobApplication {
                $application = IndustryJobApplication::create([
                    'application_id' => $applicationId,
                    'job_id' => $jobPost->id,
                    'applicant_id' => $user->id,
                    'application_type' => $validated['application_type'] ?? 'custom',
                    'full_name' => $fullName,
                    'email' => $validated['email'],
                    'phone_number' => $validated['phone_number'] ?? null,
                    'experiences' => $validated['experiences'] ?? null,
                    'current_position' => $currentPosition,
                    'expected_salary' => $validated['expected_salary'] ?? null,
                    'location' => $location,
                    'linkedin_url' => $validated['linkedin_url'] ?? null,
                    'portfolio_url' => $validated['portfolio_url'] ?? null,
                    'cover_letter' => $validated['cover_letter'] ?? null,
                    'about_yourself' => $aboutYourself,
                    'skills' => $skills,
                    'resume_path' => $resumePath,
                    'status' => JobApplicationStatus::PENDING->value,
                ]);

                foreach ($stored as $position => $entry) {
                    IndustryJobApplicationAttachment::create([
                        'application_id' => $application->id,
                        'path' => $entry['path'],
                        'original_name' => mb_substr($entry['file']->getClientOriginalName() ?: 'Attachment', 0, 255),
                        'mime_type' => $entry['file']->getClientMimeType(),
                        'size' => $entry['file']->getSize() ?: null,
                        'position' => $position,
                    ]);
                }

                return $application;
            });

            // The company owner manages applicants; the post creator may be an admin
            // (admin-posted jobs) or a deleted user (transferred companies). An owner applying to
            // their own company's job is notified too: one rule for everyone (client, 2026-12-28).
            $recipient = $jobPost->industry?->creator ?? $jobPost->creator;
            if ($recipient instanceof User) {
                $recipient->notify(new JobApplicationReceivedNotification($application, $jobPost, $user));
            }

            return $application;
        } catch (\Throwable $e) {
            foreach ($stored as $entry) {
                $this->resumes->delete($entry['path']);
            }

            throw $e;
        }
    }

    /**
     * Determine if an actor is authorized to update an application's status.
     */
    public function canManageApplication(User $actor, IndustryJobApplication $application): bool
    {
        $isAdmin = method_exists($actor, 'hasRole') && ($actor->hasRole('admin') || $actor->hasRole('super-admin'));
        if ($isAdmin) {
            return true;
        }

        $job = $application->job;
        if (! $job) {
            return false;
        }

        $isJobCreator = $job->created_by && ((int) $job->created_by === (int) $actor->id);
        $industry = $job->industry;
        $isIndustryOwner = $industry && $industry->created_by && ((int) $industry->created_by === (int) $actor->id);

        return $isJobCreator || $isIndustryOwner;
    }

    /**
     * Update an application's status and notify the applicant.
     */
    public function updateStatus(User $actor, IndustryJobApplication $application, string $newStatus): IndustryJobApplication
    {
        $previousStatus = $application->status instanceof \BackedEnum
            ? $application->status->value
            : (string) $application->status;

        $application->update([
            'status' => $newStatus,
        ]);

        // The applicant is told of every change, also when they changed it themselves as the
        // company owner (client decision, 2026-12-28: one rule for everyone).
        if ($previousStatus !== $newStatus && $application->applicant) {
            $application->applicant->notify(
                new JobApplicationStatusUpdatedNotification($application, $application->job, $newStatus, $actor)
            );
        }

        return $application;
    }

    /**
     * Generate a job-prefixed application ID that is unused across all jobs
     * (application_id is globally unique).
     */
    public function generateUniqueApplicationId(int $jobId): string
    {
        return IndustryJobApplication::generateUniqueApplicationId($jobId);
    }

    /**
     * Format skills helper.
     *
     * @return array<int, string>
     */
    public function formatSkills(mixed $skills): array
    {
        if (empty($skills)) {
            return [];
        }

        if (is_string($skills)) {
            $decoded = json_decode($skills, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $skills = $decoded;
            } else {
                $skills = explode(',', $skills);
            }
        }

        if (! is_array($skills)) {
            return [];
        }

        return array_values(array_filter(array_map(trim(...), $skills)));
    }
}
