<?php

use App\Models\Page;
use App\Models\User;
use App\Services\Media\MediaUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('public');

    $adminRole = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);
    $this->admin = User::factory()->create(['is_verified' => true]);
    $this->admin->assignRole($adminRole);

    Storage::disk('public')->put('pages/videos/old.mp4', 'old');

    $this->page = Page::create([
        'title' => 'About Us',
        'slug' => 'about-us',
        'is_active' => true,
        'features_videos' => [
            ['title' => 'Old', 'source' => 'local', 'type' => 'local_video', 'url' => null, 'path' => 'pages/videos/old.mp4', 'thumbnail' => null],
        ],
    ]);
});

function sendTutorialVideo(object $test, UploadedFile $file): TestResponse
{
    return $test->actingAs($test->admin, 'api')->post('/api/admin/pages/about-us', [
        '_method' => 'PUT',
        'videos' => [
            ['title' => 'New tutorial', 'source' => 'local', 'file' => $file],
            ['title' => 'Intro', 'source' => 'url', 'url' => 'https://youtu.be/abc'],
        ],
    ], ['Accept' => 'application/json']);
}

test('an uploaded tutorial video goes through the same processing as post videos', function (): void {
    $file = UploadedFile::fake()->create('clip.webm', 1024, 'video/webm');

    $this->mock(MediaUploadService::class)
        ->shouldReceive('processVideo')
        ->once()
        ->withArgs(fn ($uploaded, $directory): bool => $uploaded->getClientOriginalName() === 'clip.webm' && $directory === 'pages/videos')
        ->andReturnUsing(function (): array {
            Storage::disk('public')->put('pages/videos/processed.mp4', 'new');

            return ['file_path' => 'pages/videos/processed.mp4', 'type' => 'video'];
        });

    sendTutorialVideo($this, $file)->assertOk();

    $videos = $this->page->fresh()->features_videos;
    expect($videos[0])->toMatchArray(['title' => 'New tutorial', 'type' => 'local_video', 'path' => 'pages/videos/processed.mp4'])
        ->and($videos[1])->toMatchArray(['type' => 'youtube_video', 'url' => 'https://youtu.be/abc', 'path' => null]);

    Storage::disk('public')->assertMissing('pages/videos/old.mp4');
    Storage::disk('public')->assertExists('pages/videos/processed.mp4');
});

test('a tutorial video follows the post video size and format limits', function (string $name, string $mime, int $kilobytes): void {
    $this->mock(MediaUploadService::class)->shouldNotReceive('processVideo');

    sendTutorialVideo($this, UploadedFile::fake()->create($name, $kilobytes, $mime))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('file');

    expect($this->page->fresh()->features_videos[0]['path'])->toBe('pages/videos/old.mp4');
})->with([
    'larger than 200 MB' => ['big.mp4', 'video/mp4', 204801],
    'not a video format' => ['notes.pdf', 'application/pdf', 100],
]);
