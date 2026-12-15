<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('publications') || ! Schema::hasColumn('publications', 'publication_focus')) {
            return;
        }

        // Drop varchar indexes before altering publication_focus to TEXT for multi-focus JSON storage.
        try {
            Schema::table('publications', function (Blueprint $table): void {
                $table->dropIndex('idx_pub_focus_status');
            });
        } catch (\Throwable) {
        }

        try {
            Schema::table('publications', function (Blueprint $table): void {
                $table->dropIndex(['publication_focus']);
            });
        } catch (\Throwable) {
        }

        Schema::table('publications', function (Blueprint $table): void {
            $table->text('publication_focus')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('publications') || ! Schema::hasColumn('publications', 'publication_focus')) {
            return;
        }

        Schema::table('publications', function (Blueprint $table): void {
            $table->string('publication_focus', 150)->nullable()->change();
        });

        try {
            Schema::table('publications', function (Blueprint $table): void {
                $table->index('publication_focus');
                $table->index(['publication_focus', 'status'], 'idx_pub_focus_status');
            });
        } catch (\Throwable) {
        }
    }
};
