<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\IndustryJobApplication;
use App\Models\IndustryJobApplicationAttachment;
use App\Services\Job\ResumeStorage;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class JobApplicationResumeController extends Controller
{
    /**
     * Opens an applicant's CV. The route only accepts a valid, unexpired signature, which the
     * application endpoints hand out to the people allowed to see the application.
     */
    public function show(IndustryJobApplication $application, ResumeStorage $resumes): StreamedResponse
    {
        $disk = $resumes->diskFor($application->resume_path);
        abort_if($disk === null, 404);

        return Storage::disk($disk)->response(
            (string) $application->resume_path,
            $resumes->downloadName($application),
            [
                'Cache-Control' => 'private, no-store',
                'X-Robots-Tag' => 'noindex, nofollow',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }

    /**
     * Opens one of the files sent with an application, through the same kind of signed link.
     * The file must belong to the application in the link.
     */
    public function attachment(IndustryJobApplication $application, IndustryJobApplicationAttachment $attachment, ResumeStorage $resumes): StreamedResponse
    {
        abort_unless($attachment->application_id === $application->id, 404);

        $disk = $resumes->diskFor($attachment->path);
        abort_if($disk === null, 404);

        return Storage::disk($disk)->response(
            (string) $attachment->path,
            $resumes->attachmentDownloadName($attachment),
            [
                'Cache-Control' => 'private, no-store',
                'X-Robots-Tag' => 'noindex, nofollow',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }
}
