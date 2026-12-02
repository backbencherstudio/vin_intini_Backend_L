<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('user_reports')) {
            return;
        }

        // 1. Make reported_user_id nullable (some targets may belong to deactivated/orphaned owners)
        Schema::table('user_reports', function (Blueprint $table): void {
            $table->dropForeign(['reported_user_id']);
        });

        Schema::table('user_reports', function (Blueprint $table): void {
            $table->unsignedBigInteger('reported_user_id')->nullable()->change();
            $table->foreign('reported_user_id')->references('id')->on('users')->nullOnDelete();

            if (! Schema::hasColumn('user_reports', 'reportable_type')) {
                $table->string('reportable_type', 40)->default('user')->after('reported_user_id');
            }

            if (! Schema::hasColumn('user_reports', 'reportable_id')) {
                $table->unsignedBigInteger('reportable_id')->nullable()->after('reportable_type');
            }

            if (! Schema::hasColumn('user_reports', 'moderation_action')) {
                $table->string('moderation_action', 50)->nullable()->after('status');
            }

            $table->index(['reportable_type', 'reportable_id'], 'user_reports_reportable_idx');
            $table->index(['reporter_id', 'reportable_type', 'reportable_id', 'status'], 'user_reports_dedup_idx');
        });

        // 2. Backfill existing legacy user/chat reports cleanly
        DB::table('user_reports')
            ->whereNull('reportable_id')
            ->update([
                'reportable_type' => DB::raw("COALESCE(NULLIF(reportable_type, ''), 'user')"),
                'reportable_id' => DB::raw('reported_user_id'),
            ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('user_reports')) {
            return;
        }

        Schema::table('user_reports', function (Blueprint $table): void {
            $table->dropIndex('user_reports_dedup_idx');
            $table->dropIndex('user_reports_reportable_idx');

            if (Schema::hasColumn('user_reports', 'moderation_action')) {
                $table->dropColumn('moderation_action');
            }

            if (Schema::hasColumn('user_reports', 'reportable_id')) {
                $table->dropColumn('reportable_id');
            }

            if (Schema::hasColumn('user_reports', 'reportable_type')) {
                $table->dropColumn('reportable_type');
            }
        });
    }
};
