<?php

namespace App\Services\Media;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MediaUploadService
{
    public function __construct(
        private readonly ?OptimizedImageUploadService $imageUploadService = null,
    ) {}

    public function upload(UploadedFile $file, string $directory = 'posts'): array
    {
        $mime = (string) ($file->getMimeType() ?? '');

        if (str_contains($mime, 'video')) {
            return $this->processVideo($file, $directory);
        }

        return $this->processImage($file, $directory);
    }

    private function processImage(UploadedFile $file, string $directory = 'posts'): array
    {
        $imageService = $this->imageUploadService ?? app(OptimizedImageUploadService::class);

        return [
            'file_path' => $imageService->store($file, trim($directory, '/')),
            'type' => 'image',
        ];
    }

    public function processVideo(UploadedFile $file, string $directory = 'posts'): array
    {
        @set_time_limit(300);
        @ini_set('max_execution_time', '300');

        $directory = trim($directory, '/');
        $filename = $directory.'/'.Str::uuid().'.mp4';
        $inputPath = $file->getRealPath();

        Storage::disk('public')->makeDirectory($directory);
        $outputPath = Storage::disk('public')->path($filename);

        $ffmpegBinary = config('services.ffmpeg.binary', 'ffmpeg');
        $originalSize = (int) ($file->getSize() ?: ($inputPath && is_file($inputPath) ? filesize($inputPath) : 0));
        $ext = strtolower((string) $file->getClientOriginalExtension());
        $isStreamCopyContainer = in_array($ext, ['mp4', 'm4v', 'mov'], true);
        $videoMeta = $this->probeVideoMetadata($ffmpegBinary, (string) $inputPath);

        $isAlreadyCompactWebH264 = $isStreamCopyContainer
            && ($videoMeta['codec'] ?? null) === 'h264'
            && ($videoMeta['width'] ?? 0) > 0
            && ($videoMeta['width'] ?? 0) <= 1280
            && ($videoMeta['bit_rate'] ?? 0) > 0
            && ($videoMeta['bit_rate'] ?? 0) <= 900_000;

        $preferTranscodeFirst = ! $isAlreadyCompactWebH264
            && ($originalSize > (8 * 1024 * 1024) || ! $isStreamCopyContainer);

        $runCommand = function (string $command) use ($outputPath): array {
            $output = [];
            $status = 0;
            exec($command, $output, $status);

            return [
                'ok' => $status === 0 && file_exists($outputPath) && filesize($outputPath) > 0,
                'size' => file_exists($outputPath) ? (int) filesize($outputPath) : 0,
                'output' => $output,
            ];
        };

        $fastCommand = sprintf(
            '%s -i %s -c copy -movflags +faststart %s -y 2>&1',
            escapeshellcmd($ffmpegBinary),
            escapeshellarg((string) $inputPath),
            escapeshellarg($outputPath)
        );

        $transcodeCommand = sprintf(
            '%s -i %s -vf "scale=\'min(1280,iw)\':-2" -c:v libx264 -preset veryfast -crf 28 -c:a aac -b:a 96k -movflags +faststart %s -y 2>&1',
            escapeshellcmd($ffmpegBinary),
            escapeshellarg((string) $inputPath),
            escapeshellarg($outputPath)
        );

        try {
            if ($preferTranscodeFirst) {
                $transcodeResult = $runCommand($transcodeCommand);

                // Keep transcoded video only if it actually shrinks the file (or container must be converted)
                if ($transcodeResult['ok'] && ($originalSize === 0 || $transcodeResult['size'] < $originalSize || ! $isStreamCopyContainer)) {
                    return [
                        'file_path' => $filename,
                        'type' => 'video',
                    ];
                }

                if (Storage::disk('public')->exists($filename)) {
                    Storage::disk('public')->delete($filename);
                }

                // If re-encoding didn't make an MP4/MOV smaller, use lossless +faststart copy
                $fastResult = $runCommand($fastCommand);
                if ($fastResult['ok']) {
                    return [
                        'file_path' => $filename,
                        'type' => 'video',
                    ];
                }
            } else {
                $fastResult = $runCommand($fastCommand);
                if ($fastResult['ok']) {
                    return [
                        'file_path' => $filename,
                        'type' => 'video',
                    ];
                }

                if (Storage::disk('public')->exists($filename)) {
                    Storage::disk('public')->delete($filename);
                }

                $transcodeResult = $runCommand($transcodeCommand);
                if ($transcodeResult['ok']) {
                    return [
                        'file_path' => $filename,
                        'type' => 'video',
                    ];
                }
            }

            if (Storage::disk('public')->exists($filename)) {
                Storage::disk('public')->delete($filename);
            }

            \Illuminate\Support\Facades\Log::warning('Video optimization failed, storing original file.', [
                'directory' => $directory,
            ]);
        } catch (\Throwable $e) {
            if (Storage::disk('public')->exists($filename)) {
                Storage::disk('public')->delete($filename);
            }

            \Illuminate\Support\Facades\Log::error('Video processing exception, falling back to original file.', [
                'directory' => $directory,
                'message' => $e->getMessage(),
            ]);
        }

        // Guaranteed fallback: store original file directly so post creation never fails
        $extension = $file->getClientOriginalExtension() ?: 'mp4';
        $fallbackFilename = Str::uuid().'.'.$extension;
        $path = $file->storePubliclyAs($directory, $fallbackFilename, 'public');

        return [
            'file_path' => $path,
            'type' => 'video',
        ];
    }

    /**
     * Inspect video stream codec, width, and overall bitrate cleanly via ffprobe.
     *
     * @return array{codec: string|null, width: int, bit_rate: int}
     */
    private function probeVideoMetadata(string $ffmpegBinary, string $inputPath): array
    {
        if ($inputPath === '' || ! is_file($inputPath)) {
            return ['codec' => null, 'width' => 0, 'bit_rate' => 0];
        }

        $ffprobeBinary = preg_replace('/ffmpeg(\.exe)?$/i', 'ffprobe$1', $ffmpegBinary) ?: 'ffprobe';

        try {
            $command = sprintf(
                '%s -v error -select_streams v:0 -show_entries stream=codec_name,width:format=bit_rate -of json %s 2>&1',
                escapeshellcmd($ffprobeBinary),
                escapeshellarg($inputPath)
            );
            $output = [];
            $status = 0;
            exec($command, $output, $status);

            if ($status !== 0 || $output === []) {
                return ['codec' => null, 'width' => 0, 'bit_rate' => 0];
            }

            $decoded = json_decode(implode("\n", $output), true);
            if (! is_array($decoded)) {
                return ['codec' => null, 'width' => 0, 'bit_rate' => 0];
            }

            return [
                'codec' => isset($decoded['streams'][0]['codec_name'])
                    ? strtolower((string) $decoded['streams'][0]['codec_name'])
                    : null,
                'width' => (int) ($decoded['streams'][0]['width'] ?? 0),
                'bit_rate' => (int) ($decoded['format']['bit_rate'] ?? 0),
            ];
        } catch (\Throwable) {
            return ['codec' => null, 'width' => 0, 'bit_rate' => 0];
        }
    }
}
