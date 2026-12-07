<?php

namespace App\Services\Media;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Image;
use Illuminate\Support\Facades\Storage;

class OptimizedImageUploadService
{
    /**
     * MIME types that can be safely re-encoded by the image driver.
     * SVG is not rasterizable and GIF would lose animation, so both
     * are stored as-is.
     *
     * @var list<string>
     */
    private const PROCESSABLE_MIMES = [
        'image/jpeg',
        'image/jpg',
        'image/png',
        'image/webp',
        'image/avif',
        'image/bmp',
    ];

    /**
     * Store an upload on the public disk, scaling oversized images down
     * cleanly and re-encoding supported raster images to WebP.
     */
    public function store(UploadedFile $file, string $folder): string
    {
        if (! in_array($file->getMimeType(), self::PROCESSABLE_MIMES, true)) {
            return $file->store($folder, 'public');
        }

        try {
            return Image::fromUpload($file)
                ->scale(width: 1920)
                ->optimize(format: 'webp', quality: 75)
                ->storePublicly($folder, 'public');
        } catch (\Throwable) {
            return $file->store($folder, 'public');
        }
    }

    /**
     * Store an upload and return the persisted path alongside normalized
     * filename and byte size reflecting any WebP re-encoding.
     *
     * @return array{path: string, name: string, size: int}
     */
    public function storeWithMetadata(UploadedFile $file, string $folder): array
    {
        $path = $this->store($file, $folder);
        $originalName = $file->getClientOriginalName() ?: basename($path);

        if (! in_array($file->getMimeType(), self::PROCESSABLE_MIMES, true)) {
            return [
                'path' => $path,
                'name' => $originalName,
                'size' => (int) ($file->getSize() ?? 0),
            ];
        }

        $storedSize = Storage::disk('public')->exists($path)
            ? (int) Storage::disk('public')->size($path)
            : (int) ($file->getSize() ?? 0);

        return [
            'path' => $path,
            'name' => $originalName,
            'size' => $storedSize,
        ];
    }
}
