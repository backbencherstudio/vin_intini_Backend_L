<?php

declare(strict_types=1);

namespace App\Services\Messaging;

use App\Services\Media\MediaUploadService;
use App\Services\Media\OptimizedImageUploadService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Stores a chat attachment the way post media is stored: images scaled down to WebP, videos
 * compressed to 720p H.264 (kept only when smaller), and other files (PDFs, voice notes) as sent.
 */
class MessageAttachmentService
{
    public function __construct(
        private readonly OptimizedImageUploadService $images,
        private readonly MediaUploadService $media,
    ) {}

    /**
     * @param  string|null  $type  the message type; only "video" messages are compressed, so a
     *                             voice note recorded as WebM is never re-encoded as video
     * @return array{path: string, name: string, size: int}
     */
    public function store(UploadedFile $file, string $folder, ?string $type): array
    {
        if ($type !== 'video' || ! str_starts_with((string) $file->getMimeType(), 'video/')) {
            return $this->images->storeWithMetadata($file, $folder);
        }

        $path = $this->media->processVideo($file, $folder)['file_path'];
        $disk = Storage::disk('public');

        return [
            'path' => $path,
            'name' => $this->nameFor($file, $path),
            'size' => $disk->exists($path) ? (int) $disk->size($path) : (int) ($file->getSize() ?? 0),
        ];
    }

    /** The sender's file name, with the extension of what was stored (clip.mov becomes clip.mp4). */
    private function nameFor(UploadedFile $file, string $path): string
    {
        $original = $file->getClientOriginalName() ?: basename($path);
        $storedExtension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $originalExtension = strtolower(pathinfo($original, PATHINFO_EXTENSION));

        if ($storedExtension === '' || $storedExtension === $originalExtension) {
            return $original;
        }

        return pathinfo($original, PATHINFO_FILENAME).'.'.$storedExtension;
    }
}
