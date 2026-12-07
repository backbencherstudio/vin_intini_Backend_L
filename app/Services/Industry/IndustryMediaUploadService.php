<?php

namespace App\Services\Industry;

use App\Services\Media\MediaUploadService;
use App\Services\Media\OptimizedImageUploadService;
use Illuminate\Http\UploadedFile;

class IndustryMediaUploadService
{
    public function __construct(
        private readonly OptimizedImageUploadService $imageUploadService,
        private readonly MediaUploadService $mediaUploadService,
    ) {}

    public function upload(UploadedFile $file): array
    {
        $mime = $file->getMimeType() ?? '';

        if (str_starts_with($mime, 'video/')) {
            return $this->mediaUploadService->processVideo($file, 'industries/posts');
        }

        return $this->processImage($file);
    }

    private function processImage(UploadedFile $file): array
    {
        $path = $this->imageUploadService->store(
            $file,
            'industries/posts'
        );

        return [
            'file_path' => $path,
            'type' => 'image',
        ];
    }
}
