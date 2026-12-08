<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('academia_medical_residencies') || ! Schema::hasColumn('academia_medical_residencies', 'degree_types')) {
            return;
        }

        DB::transaction(function (): void {
            DB::table('academia_medical_residencies')
                ->select(['id', 'degree_types'])
                ->orderBy('id')
                ->chunkById(200, function ($rows): void {
                    foreach ($rows as $row) {
                        $decoded = is_string($row->degree_types)
                            ? json_decode($row->degree_types, true)
                            : $row->degree_types;

                        if (! is_array($decoded) || $decoded === []) {
                            continue;
                        }

                        $changed = false;
                        $updated = [];

                        foreach ($decoded as $degree) {
                            if (! is_string($degree)) {
                                $updated[] = $degree;

                                continue;
                            }

                            $trimmed = trim($degree);

                            if (strcasecmp($trimmed, 'MD-DO') === 0 || strcasecmp($trimmed, 'Residencies') === 0) {
                                $updated[] = 'Residency';
                                $changed = true;
                            } else {
                                $updated[] = $degree;
                            }
                        }

                        if (! $changed) {
                            continue;
                        }

                        $deduped = array_values(array_unique($updated, SORT_REGULAR));

                        DB::table('academia_medical_residencies')
                            ->where('id', $row->id)
                            ->update([
                                'degree_types' => json_encode($deduped),
                            ]);
                    }
                });
        });
    }

    public function down(): void
    {
        // Forward-only data migration: singular Residency rows cannot be reliably split back into legacy labels.
    }
};
