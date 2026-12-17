<?php

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Models\Page;
use App\Services\Media\OptimizedImageUploadService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PageController extends Controller
{
    public function getPageData(Request $request, $slug)
    {
        $page = Page::where('slug', $slug)->first();

        if (! $page) {
            return response()->json(['success' => false, 'message' => 'Page not found'], 404);
        }

        if (in_array($slug, ['privacy-policy', 'terms-and-conditions'])) {
            return response()->json([
                'success' => true,
                'data' => ['title' => $page->title, 'content' => $page->content],
            ], 200);
        }

        $requestedSections = $request->query('section');
        $sections = $requestedSections ? explode(',', $requestedSections) : [];

        $responseData = ['title' => $page->title];

        if ($sections === [] || in_array('content', $sections)) {
            $responseData['content'] = $page->content;
        }

        // 1. Core Values (Vision, Mission, Strategy)
        if ($sections === [] || in_array('core_values', $sections)) {
            $responseData['core_values'] = [
                'vision' => $page->vision,
                'mission' => $page->mission,
                'strategy' => $page->strategy,
            ];
        }

        // 2. Founder Info
        if ($sections === [] || in_array('founder', $sections)) {
            $founder = $page->founder_info ?? [];
            if (isset($founder['photo'])) {
                $founder['photo_url'] = asset('storage/'.$founder['photo']);
            }
            $responseData['founder'] = $founder;
        }

        // 3. What We Do (Diagram)
        if ($sections === [] || in_array('what_we_do', $sections)) {
            $responseData['what_we_do'] = [
                'diagram_url' => $page->what_we_do_image ? asset('storage/'.$page->what_we_do_image) : null,
            ];
        }

        // 4. Team Members
        if ($sections === [] || in_array('team', $sections)) {
            $responseData['team'] = collect($page->team_members ?? [])->map(fn ($member): array => [
                'name' => $member['name'] ?? '',
                'title' => $member['title'] ?? '',
                'bio' => $member['bio'] ?? '',
                'photo' => $member['photo'] ?? null,
                'photo_url' => ! empty($member['photo']) ? asset('storage/'.$member['photo']) : null,
                'is_active' => Page::rowIsActive($member),
            ]);
        }

        // 4b. Testimonies
        if ($sections === [] || in_array('testimonials', $sections)) {
            $responseData['testimonials'] = collect($page->testimonials ?? [])->map(fn ($item): array => [
                'name' => $item['name'] ?? '',
                'title' => $item['title'] ?? '',
                'location' => $item['location'] ?? '',
                'review' => $item['review'] ?? '',
                'rating' => (int) ($item['rating'] ?? 5),
                'photo' => $item['photo'] ?? null,
                'photo_url' => ! empty($item['photo']) ? asset('storage/'.$item['photo']) : null,
                'is_active' => Page::rowIsActive($item),
            ])->values();
        }

        if ($sections === [] || in_array('section_settings', $sections)) {
            $responseData['section_settings'] = $page->sectionSettings();
        }

        // 5. Videos
        if ($sections === [] || in_array('videos', $sections)) {
            $responseData['videos'] = collect($page->features_videos ?? [])->map(fn ($video): array => [
                'title' => $video['title'] ?? '',
                'source' => $video['source'] ?? '',
                'type' => $video['type'] ?? '',
                'url' => $video['url'] ?? null,
                'path' => $video['path'] ?? null,
                'thumbnail' => $video['thumbnail'] ?? null,
                'file_url' => isset($video['path']) ? asset('storage/'.$video['path']) : null,
                'thumbnail_url' => isset($video['thumbnail']) ? asset('storage/'.$video['thumbnail']) : null,
            ]);
        }

        // 6. FAQs
        if ($sections === [] || in_array('faqs', $sections)) {
            $responseData['faqs'] = $page->faqs ?? [];
        }

        // 7. Leading Institutions
        if ($sections === [] || in_array('leading_institutions', $sections)) {
            $responseData['leading_institutions'] = collect($page->leading_institutions ?? [])
                ->map(fn ($item): array => [
                    'name' => $item['name'] ?? '',
                    'description' => $item['description'] ?? '',
                    'website' => $item['website'] ?? '',
                    'logo' => $item['logo'] ?? null,
                    'logo_url' => ! empty($item['logo']) ? asset('storage/'.$item['logo']) : null,
                    'is_active' => isset($item['is_active'])
                        ? (filter_var($item['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true)
                        : true,
                ])->values();
        }

        return response()->json([
            'success' => true,
            'data' => $responseData,
        ], 200);
    }

    public function update(Request $request, $slug, OptimizedImageUploadService $imageUploadService)
    {
        $page = Page::where('slug', $slug)->firstOrFail();

        $rules = [
            'title' => 'sometimes|string|max:255',
            'founder_photo' => 'sometimes|nullable|image|mimes:jpeg,png,jpg,webp|max:5120',
            'team.*.photo' => 'sometimes|nullable',
            'videos.*.file' => 'sometimes|nullable',
            'videos.*.thumbnail' => 'sometimes|nullable',
            'leading_institutions.*.logo' => 'sometimes|nullable',
            'testimonials.*.photo' => 'sometimes|nullable',
            'testimonials.*.name' => 'sometimes|nullable|string|max:255',
            'testimonials.*.title' => 'sometimes|nullable|string|max:255',
            'testimonials.*.location' => 'sometimes|nullable|string|max:255',
            'testimonials.*.review' => 'sometimes|nullable|string|max:2000',
            'testimonials.*.rating' => 'sometimes|nullable|integer|between:1,5',
            'section_settings' => 'sometimes|nullable|array',
        ];

        $request->validate($rules);

        if ($request->has('team')) {
            foreach ($this->requestRows($request, 'team') as $index => $item) {
                if ($request->hasFile("team.$index.photo")) {
                    $fileValidator = validator(
                        ['photo' => $request->file("team.$index.photo")],
                        ['photo' => 'image|mimes:jpeg,png,jpg,webp|max:5120']
                    );
                    if ($fileValidator->fails()) {
                        throw new ValidationException($fileValidator);
                    }
                }
            }
        }

        if ($request->has('testimonials')) {
            foreach ($this->requestRows($request, 'testimonials') as $index => $item) {
                if ($request->hasFile("testimonials.$index.photo")) {
                    $fileValidator = validator(
                        ['photo' => $request->file("testimonials.$index.photo")],
                        ['photo' => 'image|mimes:jpeg,png,jpg,webp|max:5120']
                    );
                    if ($fileValidator->fails()) {
                        throw new ValidationException($fileValidator);
                    }
                }
            }
        }

        if ($request->has('videos')) {
            foreach ($this->requestRows($request, 'videos') as $index => $item) {
                if ($request->hasFile("videos.$index.file")) {
                    $fileValidator = validator(
                        ['file' => $request->file("videos.$index.file")],
                        ['file' => 'mimes:mp4,mov,avi,wmv|max:102400']
                    );
                    if ($fileValidator->fails()) {
                        throw new ValidationException($fileValidator);
                    }
                }
                if ($request->hasFile("videos.$index.thumbnail")) {
                    $fileValidator = validator(
                        ['thumbnail' => $request->file("videos.$index.thumbnail")],
                        ['thumbnail' => 'image|mimes:jpeg,png,jpg,webp|max:5120']
                    );
                    if ($fileValidator->fails()) {
                        throw new ValidationException($fileValidator);
                    }
                }
            }
        }

        if ($request->has('leading_institutions')) {
            foreach ($this->requestRows($request, 'leading_institutions') as $index => $item) {
                if ($request->hasFile("leading_institutions.$index.logo")) {
                    $fileValidator = validator(
                        ['logo' => $request->file("leading_institutions.$index.logo")],
                        ['logo' => 'file|mimes:jpeg,png,jpg,webp,svg|max:5120']
                    );
                    if ($fileValidator->fails()) {
                        throw new ValidationException($fileValidator);
                    }
                }
            }
        }

        $page->fill(
            $request->only([
                'title',
                'content',
                'vision',
                'mission',
                'strategy',
            ])
        );

        // Basic fields update

        if (
            $request->hasAny([
                'founder_name',
                'founder_designation',
                'founder_bio',
                'founder_signature',
                'founder_photo',
            ])
        ) {

            $founder = $page->founder_info ?? [];

            if ($request->has('founder_name')) {
                $founder['name'] = $request->founder_name;
            }

            if ($request->has('founder_designation')) {
                $founder['designation'] = $request->founder_designation;
            }

            if ($request->has('founder_bio')) {
                $founder['bio'] = $request->founder_bio;
            }

            if ($request->has('founder_signature')) {
                $founder['signature'] = $request->founder_signature;
            }
            if ($request->hasFile('founder_photo')) {

                if (! empty($founder['photo'])) {
                    Storage::disk('public')
                        ->delete($founder['photo']);
                }

                $founder['photo'] =
                    $imageUploadService->store($request->file('founder_photo'), 'pages/founder');
            }

            $page->founder_info = $founder;
        }

        // Team Members: the request is the full list, so removed rows are dropped and each
        // row keeps the photo it was sent with (raw stored path), which survives reordering.

        if ($request->has('team')) {
            $oldTeam = $page->team_members ?? [];
            $newTeam = [];

            foreach ($this->requestRows($request, 'team') as $index => $member) {
                $photo = $this->keptPath($member['photo'] ?? null, array_column($oldTeam, 'photo'));

                if ($request->hasFile("team.$index.photo")) {
                    $photo = $imageUploadService->store($request->file("team.$index.photo"), 'pages/team');
                }

                $newTeam[] = [
                    'name' => $member['name'] ?? null,
                    'title' => $member['title'] ?? null,
                    'bio' => $member['bio'] ?? null,
                    'photo' => $photo,
                    // FormData sends booleans as strings, and (bool) "false" would be true.
                    'is_active' => Page::rowIsActive($member),
                ];
            }

            $this->deleteUnusedFiles(array_column($oldTeam, 'photo'), array_column($newTeam, 'photo'));
            $page->team_members = $newTeam;
        }

        // Testimonies: rebuilt from the full list in the same way as team members.
        if ($request->has('testimonials')) {
            $oldTestimonials = $page->testimonials ?? [];
            $newTestimonials = [];

            foreach ($this->requestRows($request, 'testimonials') as $index => $item) {
                $photo = $this->keptPath($item['photo'] ?? null, array_column($oldTestimonials, 'photo'));

                if ($request->hasFile("testimonials.$index.photo")) {
                    $photo = $imageUploadService->store($request->file("testimonials.$index.photo"), 'pages/testimonials');
                }

                $rating = (int) ($item['rating'] ?? 5);

                $newTestimonials[] = [
                    'name' => $item['name'] ?? null,
                    'title' => $item['title'] ?? null,
                    'location' => $item['location'] ?? null,
                    'review' => $item['review'] ?? null,
                    'rating' => $rating >= 1 && $rating <= 5 ? $rating : 5,
                    'photo' => $photo,
                    'is_active' => Page::rowIsActive($item),
                ];
            }

            $this->deleteUnusedFiles(array_column($oldTestimonials, 'photo'), array_column($newTestimonials, 'photo'));
            $page->testimonials = $newTestimonials;
        }

        // Whole-section switches; only known sections are stored.
        if (is_array($request->input('section_settings'))) {
            $settings = $page->section_settings ?? [];
            foreach (Page::TOGGLEABLE_SECTIONS as $section) {
                if (array_key_exists($section, $request->input('section_settings'))) {
                    $settings[$section] = filter_var(
                        $request->input("section_settings.$section"),
                        FILTER_VALIDATE_BOOLEAN,
                        FILTER_NULL_ON_FAILURE
                    ) ?? true;
                }
            }
            $page->section_settings = $settings;
        }

        // Videos: rebuilt from the request in the same way as team members.

        if ($request->has('videos')) {
            $oldVideos = $page->features_videos ?? [];
            $oldPaths = array_column($oldVideos, 'path');
            $oldThumbnails = array_column($oldVideos, 'thumbnail');
            $newVideos = [];

            foreach ($this->requestRows($request, 'videos') as $index => $video) {
                $source = $video['source'] ?? null;
                $thumbnail = $this->keptPath($video['thumbnail'] ?? null, $oldThumbnails);

                if ($source === 'url') {
                    $type = 'youtube_video';
                    $url = $video['url'] ?? null;
                    $path = null;
                } else {
                    $type = 'local_video';
                    $url = null;
                    $path = $this->keptPath($video['path'] ?? null, $oldPaths);

                    if ($request->hasFile("videos.$index.file")) {
                        $path = $this->processAboutVideo($request->file("videos.$index.file"));
                    }
                }

                if ($request->hasFile("videos.$index.thumbnail")) {
                    $thumbnail = $imageUploadService->store(
                        $request->file("videos.$index.thumbnail"),
                        'pages/videos/thumbnails'
                    );
                }

                $newVideos[] = [
                    'title' => $video['title'] ?? null,
                    'source' => $source,
                    'type' => $type,
                    'url' => $url,
                    'path' => $path,
                    'thumbnail' => $thumbnail,
                ];
            }

            $this->deleteUnusedFiles($oldPaths, array_column($newVideos, 'path'));
            $this->deleteUnusedFiles($oldThumbnails, array_column($newVideos, 'thumbnail'));
            $page->features_videos = $newVideos;
        }

        // FAQ

        if ($request->has('faqs')) {
            $page->faqs = array_values($this->requestRows($request, 'faqs'));
        }

        // Leading Institutions JSON

        if ($request->has('leading_institutions')) {
            $oldInstitutions = $page->leading_institutions ?? [];
            $oldLogos = array_column($oldInstitutions, 'logo');
            $newInstitutions = [];

            foreach ($this->requestRows($request, 'leading_institutions') as $index => $item) {
                $logoPath = $this->keptPath($item['logo'] ?? null, $oldLogos);

                if ($request->hasFile("leading_institutions.$index.logo")) {
                    $logoPath = $imageUploadService->store(
                        $request->file("leading_institutions.$index.logo"),
                        'pages/institutions'
                    );
                }

                // FormData sends booleans as strings, and (bool) "false" would be true.
                $isActive = array_key_exists('is_active', $item)
                    ? filter_var($item['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
                    : null;

                $newInstitutions[] = [
                    'name' => $item['name'] ?? '',
                    'description' => $item['description'] ?? '',
                    'website' => $item['website'] ?? '',
                    'logo' => $logoPath,
                    'is_active' => $isActive ?? true,
                ];
            }

            $this->deleteUnusedFiles($oldLogos, array_column($newInstitutions, 'logo'));
            $page->leading_institutions = $newInstitutions;
        }

        $page->save();

        return response()->json([
            'status' => true,
            'message' => 'Page updated successfully',
            'data' => $page->fresh(),
        ]);
    }

    /**
     * Rows of a list field, keyed by their request index. An empty list arrives as null
     * (FormData cannot send an empty array).
     *
     * @return array<int, array<string, mixed>>
     */
    private function requestRows(Request $request, string $key): array
    {
        // all() merges uploaded files in, so a row that only carries a file is still seen.
        // Keys are kept because uploads are addressed as "{$key}.{index}.photo".
        $rows = $request->all()[$key] ?? null;

        if (! is_array($rows)) {
            return [];
        }

        $rows = array_filter($rows, is_array(...));
        ksort($rows);

        return $rows;
    }

    /**
     * A stored path sent back by the client is kept only if this page already owned it.
     *
     * @param  array<int, mixed>  $ownedPaths
     */
    private function keptPath(mixed $candidate, array $ownedPaths): ?string
    {
        if (! is_string($candidate) || $candidate === '') {
            return null;
        }

        return in_array($candidate, $ownedPaths, true) ? $candidate : null;
    }

    /**
     * @param  array<int, mixed>  $oldPaths
     * @param  array<int, mixed>  $keptPaths
     */
    private function deleteUnusedFiles(array $oldPaths, array $keptPaths): void
    {
        foreach (array_unique(array_filter($oldPaths, is_string(...))) as $path) {
            if ($path !== '' && ! in_array($path, $keptPaths, true)) {
                Storage::disk('public')->delete($path);
            }
        }
    }

    private function processAboutVideo($file)
    {
        $filename = 'pages/videos/'.Str::uuid().'.mp4';
        $inputPath = $file->getRealPath();
        $outputPath = storage_path('app/public/'.$filename);

        if (! Storage::disk('public')->exists('pages/videos')) {
            Storage::disk('public')->makeDirectory('pages/videos');
        }

        $ffmpegPath = strtoupper(substr(PHP_OS, 0, 3)) === 'WIN'
            ? 'C:/ffmpeg/bin/ffmpeg.exe'
            : '/usr/bin/ffmpeg';

        $command = sprintf(
            '"%s" -i %s -vf "scale=\'min(1280,iw)\':-2" -c:v libx264 -preset superfast -crf 28 -movflags +faststart -c:a aac -b:a 128k %s -y 2>&1',
            $ffmpegPath,
            escapeshellarg($inputPath),
            escapeshellarg($outputPath)
        );

        exec($command, $output, $status);

        if ($status !== 0) {
            Log::error('FFmpeg Error: '.implode("\n", $output));

            return $file->store('pages/videos', 'public');
        }

        return $filename;
    }
}
