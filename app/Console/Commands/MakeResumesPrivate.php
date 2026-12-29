<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Job\ResumeStorage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Moves applicants' CVs from the public disk to the private one. Each file is copied, checked
 * byte for byte, and only then removed from the public disk; a file already on the private disk
 * is left alone. Safe to run more than once. Paths stay the same, so no database change.
 */
class MakeResumesPrivate extends Command
{
    protected $signature = 'resumes:make-private {--dry-run : List what would move without changing anything}';

    protected $description = 'Move job applicants\' CVs from the public disk to the private disk';

    public function handle(): int
    {
        $public = Storage::disk(ResumeStorage::LEGACY_DISK);
        $private = Storage::disk(ResumeStorage::PRIVATE_DISK);
        $dryRun = (bool) $this->option('dry-run');

        $files = $public->allFiles(ResumeStorage::DIRECTORY);
        $moved = $skipped = $failed = 0;

        foreach ($files as $path) {
            if ($private->exists($path)) {
                // Already copied before: drop the public copy only if it is the same file.
                if (! $dryRun && $this->sameFile($public->path($path), $private->path($path))) {
                    $public->delete($path);
                }
                $skipped++;

                continue;
            }

            if ($dryRun) {
                $this->line("would move {$path}");
                $moved++;

                continue;
            }

            $stream = $public->readStream($path);
            $written = $stream !== null && $private->writeStream($path, $stream);
            if (is_resource($stream)) {
                fclose($stream);
            }

            if ($written && $this->sameFile($public->path($path), $private->path($path))) {
                $public->delete($path);
                $moved++;
            } else {
                // Keep the public copy; the app still finds it there.
                $private->delete($path);
                $this->error("could not move {$path}");
                $failed++;
            }
        }

        $this->info(sprintf(
            '%s: %d moved, %d already private, %d failed (of %d CV files).',
            $dryRun ? 'Dry run' : 'Done',
            $moved,
            $skipped,
            $failed,
            count($files),
        ));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function sameFile(string $a, string $b): bool
    {
        return is_file($a) && is_file($b) && filesize($a) === filesize($b) && hash_file('sha256', $a) === hash_file('sha256', $b);
    }
}
