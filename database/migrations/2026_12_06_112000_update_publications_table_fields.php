<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Consolidate publications schema enhancements:
     * - Make website_url nullable and default status to 'published'
     * - Add publication_focus column and lookup indexes
     * - Add unique_views_count column and backfill from existing views_count
     */
    public function up(): void
    {
        Schema::table('publications', function (Blueprint $table): void {
            $table->string('website_url', 1000)->nullable()->change();
            $table->string('status')->default('published')->change();

            if (! Schema::hasColumn('publications', 'publication_focus')) {
                $table->string('publication_focus', 150)->nullable()->after('publication_type')->index();
                $table->index(['publication_focus', 'status'], 'idx_pub_focus_status');
            }

            if (! Schema::hasColumn('publications', 'unique_views_count')) {
                $table->unsignedBigInteger('unique_views_count')->default(0)->after('views_count');
            }
        });

        DB::statement('UPDATE publications SET unique_views_count = views_count WHERE unique_views_count = 0 AND views_count > 0');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('publications', 'unique_views_count')) {
            Schema::table('publications', function (Blueprint $table): void {
                $table->dropColumn('unique_views_count');
            });
        }

        if (Schema::hasColumn('publications', 'publication_focus')) {
            Schema::table('publications', function (Blueprint $table): void {
                $table->dropIndex('idx_pub_focus_status');
                $table->dropIndex(['publication_focus']);
                $table->dropColumn('publication_focus');
            });
        }

        DB::table('publications')->whereNull('website_url')->update(['website_url' => '']);

        Schema::table('publications', function (Blueprint $table): void {
            $table->string('website_url', 1000)->nullable(false)->change();
            $table->string('status')->default('active')->change();
        });
    }
};
