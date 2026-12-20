<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AcademiaPostBaccalaureateCategory;
use App\Models\AcademiaPostBaccalaureateProgram;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-off clean-up of the Post-Baccalaureate filter (client request, December 2026).
 *
 * Degree names such as "MS" or "MA" were stored as filter categories. This command writes
 * the degree into the program's new program_details field, takes the degree category off
 * the program and then deletes degree categories that no program uses any more.
 *
 * It never overwrites program details that are already filled in, and never leaves a
 * program without a category. Safe to run more than once.
 */
class MovePostBaccalaureateDegreesToDetails extends Command
{
    protected $signature = 'academia:move-postbacc-degrees {--dry-run : Show what would change without saving anything}';

    protected $description = 'Move degree categories (MS, MA, ...) of post-baccalaureate programs into their program details';

    /**
     * Categories that are degree names rather than program types.
     *
     * @var list<string>
     */
    public const DEGREE_CATEGORIES = [
        'MS', 'MSHS', 'MSBS/MBS', 'MBMS', 'MBS', 'MBS (Online)', 'MPS', 'MEDR',
        'IMS', 'IMHS', 'MABS', 'MA', 'MHS', 'MATS', 'PMAE',
    ];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $degreeCategories = AcademiaPostBaccalaureateCategory::query()
            ->whereIn('name', self::DEGREE_CATEGORIES)
            ->get();

        if ($degreeCategories->isEmpty()) {
            $this->info('No degree categories found. Nothing to do.');

            return self::SUCCESS;
        }

        $degreeIds = $degreeCategories->pluck('id')->all();

        $programs = AcademiaPostBaccalaureateProgram::query()
            ->with('categories')
            ->whereHas('categories', fn ($q) => $q->whereIn('academia_post_baccalaureate_categories.id', $degreeIds))
            ->orderBy('id')
            ->get();

        $moved = [];
        $skipped = [];

        foreach ($programs as $program) {
            $degrees = $program->categories->whereIn('id', $degreeIds);
            $others = $program->categories->whereNotIn('id', $degreeIds);

            if ($others->isEmpty()) {
                $skipped[] = [$program->id, $program->program_name, 'only degree categories, would be left without a category'];

                continue;
            }

            $details = filled($program->program_details)
                ? $program->program_details
                : $degrees->pluck('name')->implode(', ');

            $moved[] = [
                'program' => $program,
                'details' => $details,
                'degree_ids' => $degrees->pluck('id')->all(),
                'label' => $degrees->pluck('name')->implode(', '),
            ];
        }

        $this->table(
            ['ID', 'Institution', 'Degree category', 'Program details after'],
            array_map(fn (array $row): array => [
                $row['program']->id,
                $row['program']->program_name,
                $row['label'],
                $row['details'],
            ], $moved)
        );

        foreach ($skipped as [$id, $name, $reason]) {
            $this->warn("Skipped #{$id} {$name}: {$reason}");
        }

        if ($dryRun) {
            $emptyAfter = $degreeCategories->filter(function (AcademiaPostBaccalaureateCategory $category) use ($moved): bool {
                $remaining = $category->programs()->count()
                    - collect($moved)->filter(fn (array $row): bool => in_array($category->id, $row['degree_ids'], true))->count();

                return $remaining === 0;
            });

            $this->info(sprintf(
                'Dry run: %d program(s) would change, %d skipped, %d degree categor(ies) would be deleted: %s',
                count($moved),
                count($skipped),
                $emptyAfter->count(),
                $emptyAfter->pluck('name')->implode(', ')
            ));

            return self::SUCCESS;
        }

        $deleted = DB::transaction(function () use ($moved, $degreeCategories): array {
            foreach ($moved as $row) {
                /** @var AcademiaPostBaccalaureateProgram $program */
                $program = $row['program'];

                if (blank($program->program_details)) {
                    $program->update(['program_details' => $row['details']]);
                }

                $program->categories()->detach($row['degree_ids']);
            }

            $deleted = [];

            foreach ($degreeCategories as $category) {
                if ($category->programs()->count() === 0) {
                    $deleted[] = $category->name;
                    $category->delete();
                }
            }

            return $deleted;
        });

        $this->info(sprintf(
            'Done: %d program(s) changed, %d skipped, %d degree categor(ies) deleted: %s',
            count($moved),
            count($skipped),
            count($deleted),
            implode(', ', $deleted)
        ));

        return self::SUCCESS;
    }
}
