<?php

namespace App\Models;

use App\Models\Concerns\GeneratesPrefixedPublicId;
use App\Services\Job\ResumeStorage;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class IndustryJobApplication extends Model
{
    use GeneratesPrefixedPublicId, HasFactory;

    protected $table = 'industry_job_applications';

    protected $fillable = [
        'application_id',
        'job_id',
        'applicant_id',
        'application_type',
        'full_name',
        'email',
        'phone_number',
        'experiences',
        'current_position',
        'expected_salary',
        'location',
        'linkedin_url',
        'portfolio_url',
        'cover_letter',
        'about_yourself',
        'skills',
        'resume_path',
        'status',
    ];

    protected static function booted(): void
    {
        static::creating(function (IndustryJobApplication $application): void {
            if (empty($application->application_id)) {
                $application->application_id = static::generateUniqueApplicationId((int) ($application->job_id ?: 1));
            }
        });
    }

    /**
     * Generate a job-scoped unique application ID (retried until unused; suffix starts with a letter).
     * Incorporates job_id as prefix with dynamic suffix length:
     * - 1 to 3 digit job IDs produce a clean 6-character code (e.g. 7K9M2X, 42B97Q, 500X8F)
     * - 4+ digit job IDs scale cleanly with at least 3 random chars (e.g. 1000X8F -> 7 chars)
     */
    public static function generateUniqueApplicationId(int $jobId): string
    {
        return static::generatePrefixedPublicId($jobId, 'application_id', 10);
    }

    protected $casts = [
        'skills' => 'array',
        'expected_salary' => 'decimal:2',
    ];

    public function job(): BelongsTo
    {
        return $this->belongsTo(IndustryJobPost::class, 'job_id');
    }

    public function applicant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'applicant_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(IndustryJobApplicationAttachment::class, 'application_id')
            ->orderBy('position')
            ->orderBy('id');
    }

    /**
     * Every file sent with the application, each with a short-lived signed link. An application
     * from before multiple files has only its CV, listed as the one file.
     *
     * @return list<array{id: int|null, name: string, size: int|null, url: string|null}>
     */
    public function attachmentList(): array
    {
        $resumes = app(ResumeStorage::class);
        $files = $this->relationLoaded('attachments') ? $this->attachments : $this->attachments()->get();

        if ($files->isEmpty()) {
            $url = $this->resume_url;

            return $url === null ? [] : [[
                'id' => null,
                'name' => $resumes->downloadName($this),
                'size' => null,
                'url' => $url,
            ]];
        }

        return $files->map(fn (IndustryJobApplicationAttachment $file): array => [
            'id' => $file->id,
            'name' => $file->original_name,
            'size' => $file->size,
            'url' => $resumes->temporaryAttachmentUrl($file),
        ])->values()->all();
    }

    /** A short-lived signed link: CVs are private files (see ResumeStorage). */
    public function getResumeUrlAttribute(): ?string
    {
        return app(ResumeStorage::class)->temporaryUrl($this);
    }
}
