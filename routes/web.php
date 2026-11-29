<?php

declare(strict_types=1);

use App\Http\Controllers\Api\SecuritySettingsController;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/welcome');
Route::get('/welcome', fn (): Factory|View => view('welcome'))->name('welcome');

Route::get('/payment/success', fn (): Factory|View => view('payment-success'))->name('payment.success');
Route::get('/payment/cancel', fn (): Factory|View => view('payment-cancel'))->name('payment.cancel');
Route::get('/subscription-test', function (): Factory|View {
    abort_if(app()->isProduction(), 404);

    return view('subscription-test');
})->name('subscription.test');

// Security Routes when user clicks on the email link for suspicious login activities
Route::get('/security/email-resolve/{id}', [SecuritySettingsController::class, 'resolveFromEmail'])
    ->name('security.email-resolve')->middleware('signed');
Route::post('/security/update-password', [SecuritySettingsController::class, 'updatePasswordFromAlert'])
    ->name('security.update-password')->middleware('signed');

// Media streaming routes with full HTTP 206 Byte-Range support for smooth scrubbing and seeking
Route::get('/storage/posts/{filename}', function (string $filename) {
    $safeName = basename($filename);
    $baseDir = realpath(storage_path('app/public/posts'));
    $path = $baseDir ? realpath($baseDir.DIRECTORY_SEPARATOR.$safeName) : false;
    if (! $baseDir || ! $path || ! str_starts_with($path, $baseDir.DIRECTORY_SEPARATOR) || ! is_file($path)) {
        abort(404);
    }

    return response()->file($path, [
        'Accept-Ranges' => 'bytes',
        'Cache-Control' => 'public, max-age=604800',
    ]);
});

Route::get('/storage/industries/posts/{filename}', function (string $filename) {
    $safeName = basename($filename);
    $baseDir = realpath(storage_path('app/public/industries/posts'));
    $path = $baseDir ? realpath($baseDir.DIRECTORY_SEPARATOR.$safeName) : false;
    if (! $baseDir || ! $path || ! str_starts_with($path, $baseDir.DIRECTORY_SEPARATOR) || ! is_file($path)) {
        abort(404);
    }

    return response()->file($path, [
        'Accept-Ranges' => 'bytes',
        'Cache-Control' => 'public, max-age=604800',
    ]);
});

// Sub-route files: Admin Web Panel & Web Auth
require __DIR__.'/web/admin.php';
require __DIR__.'/web/auth.php';
