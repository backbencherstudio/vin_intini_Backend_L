<?php

declare(strict_types=1);

namespace App\Services\Job;

use App\Models\IndustryJobApplication;
use App\Models\IndustryJobApplicationAttachment;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Job applicants' CVs hold private details (address, phone), so they live on the private disk
 * and open only through a short-lived signed link. The link is handed out only by the endpoints
 * that already decide who may see an application (the company, admins, the applicant).
 *
 * CVs uploaded before this sat on the public disk; they are still found there until
 * `php artisan resumes:make-private` has moved them.
 */
class ResumeStorage
{
    public const DIRECTORY = 'resumes/industry_jobs';

    public const PRIVATE_DISK = 'local';

    public const LEGACY_DISK = 'public';

    /** How long a CV link works after the page that shows it was loaded. */
    public const LINK_MINUTES = 60;

    public function store(UploadedFile $file): string
    {
        return $file->store(self::DIRECTORY, self::PRIVATE_DISK);
    }

    /** The disk that holds the file, or null when it is gone. */
    public function diskFor(?string $path): ?string
    {
        if (! $this->isStoredPath($path)) {
            return null;
        }

        foreach ([self::PRIVATE_DISK, self::LEGACY_DISK] as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return $disk;
            }
        }

        return null;
    }

    public function delete(?string $path): void
    {
        if (! $this->isStoredPath($path)) {
            return;
        }

        foreach ([self::PRIVATE_DISK, self::LEGACY_DISK] as $disk) {
            Storage::disk($disk)->delete($path);
        }
    }

    /**
     * A signed link to the CV that stops working after LINK_MINUTES. Signed on the path only, so it
     * keeps working behind the proxy whatever scheme or host the app sees.
     */
    public function temporaryUrl(IndustryJobApplication $application): ?string
    {
        if (! $this->isStoredPath($application->resume_path) || ! $application->getKey()) {
            return null;
        }

        return url(URL::temporarySignedRoute(
            'job-applications.resume',
            now()->addMinutes(self::LINK_MINUTES),
            ['application' => $application->getKey()],
            absolute: false,
        ));
    }

    /** A signed link to one of an application's files, like temporaryUrl(). */
    public function temporaryAttachmentUrl(IndustryJobApplicationAttachment $attachment): ?string
    {
        if (! $this->isStoredPath($attachment->path) || ! $attachment->getKey()) {
            return null;
        }

        return url(URL::temporarySignedRoute(
            'job-applications.attachment',
            now()->addMinutes(self::LINK_MINUTES),
            ['application' => $attachment->application_id, 'attachment' => $attachment->getKey()],
            absolute: false,
        ));
    }

    /** The name the applicant gave the file, without characters unsafe in a download header. */
    public function attachmentDownloadName(IndustryJobApplicationAttachment $attachment): string
    {
        $extension = strtolower(pathinfo((string) $attachment->path, PATHINFO_EXTENSION)) ?: 'pdf';
        $base = Str::of(pathinfo((string) $attachment->original_name, PATHINFO_FILENAME))
            ->ascii()->replaceMatches('/[^A-Za-z0-9 ._-]/', '')->squish()->limit(80, '');

        return ($base->isNotEmpty() ? (string) $base : 'Attachment').'.'.$extension;
    }

    /** "CV - Jane Doe.pdf": a readable name for the browser's download, without unsafe characters. */
    public function downloadName(IndustryJobApplication $application): string
    {
        $name = Str::of((string) $application->full_name)->ascii()->replaceMatches('/[^A-Za-z0-9 ._-]/', '')->squish()->limit(60, '');
        $extension = pathinfo((string) $application->resume_path, PATHINFO_EXTENSION) ?: 'pdf';

        return 'CV'.($name->isNotEmpty() ? ' - '.$name : '').'.'.strtolower($extension);
    }

    private function isStoredPath(?string $path): bool
    {
        return is_string($path) && $path !== '' && ! Str::startsWith($path, ['http://', 'https://']) && ! str_contains($path, '..');
    }
}
