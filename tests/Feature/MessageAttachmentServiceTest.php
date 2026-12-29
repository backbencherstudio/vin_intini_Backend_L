<?php

declare(strict_types=1);

use App\Services\Media\MediaUploadService;
use App\Services\Messaging\MessageAttachmentService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('public');
});

test('a video message is compressed like a post video and keeps the sender\'s name with the new extension', function (): void {
    $this->mock(MediaUploadService::class, function ($mock): void {
        $mock->shouldReceive('processVideo')->once()
            ->withArgs(fn (UploadedFile $file, string $folder): bool => $folder === 'conversations/7')
            ->andReturnUsing(function (): array {
                Storage::disk('public')->put('conversations/7/compressed.mp4', str_repeat('v', 1234));

                return ['file_path' => 'conversations/7/compressed.mp4', 'type' => 'video'];
            });
    });

    $stored = app(MessageAttachmentService::class)->store(
        UploadedFile::fake()->create('Holiday clip.mov', 5000, 'video/quicktime'),
        'conversations/7',
        'video',
    );

    expect($stored)->toBe([
        'path' => 'conversations/7/compressed.mp4',
        'name' => 'Holiday clip.mp4',
        'size' => 1234,
    ]);
});

test('voice notes and files are stored as sent, never re-encoded as video', function (string $type, string $name, string $mime): void {
    $this->mock(MediaUploadService::class, fn ($mock) => $mock->shouldNotReceive('processVideo'));

    $stored = app(MessageAttachmentService::class)->store(
        UploadedFile::fake()->create($name, 40, $mime),
        'conversations/7',
        $type,
    );

    expect($stored['name'])->toBe($name);
    Storage::disk('public')->assertExists($stored['path']);
})->with([
    'voice note recorded as WebM' => ['voice', 'voice.webm', 'video/webm'],
    'a PDF' => ['file', 'report.pdf', 'application/pdf'],
    'a video sent as a plain file' => ['file', 'raw.mp4', 'video/mp4'],
]);

test('an image message is still scaled down to WebP', function (): void {
    $stored = app(MessageAttachmentService::class)->store(
        UploadedFile::fake()->image('photo.jpg', 2600, 1300),
        'conversations/7',
        'image',
    );

    expect($stored['path'])->toEndWith('.webp');
    expect(getimagesize(Storage::disk('public')->path($stored['path']))[0])->toBe(1920);
});
