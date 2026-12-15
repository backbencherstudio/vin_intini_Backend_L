<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('user_reports')) {
            return;
        }

        Schema::table('user_reports', function (Blueprint $table): void {
            if (! Schema::hasColumn('user_reports', 'admin_note')) {
                $table->text('admin_note')->nullable()->after('status');
            }

            if (! Schema::hasColumn('user_reports', 'reviewed_by')) {
                $table->unsignedBigInteger('reviewed_by')->nullable()->after('admin_note');
                $table->foreign('reviewed_by')->references('id')->on('users')->nullOnDelete();
            }

            if (! Schema::hasColumn('user_reports', 'reviewed_at')) {
                $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('user_reports')) {
            return;
        }

        Schema::table('user_reports', function (Blueprint $table): void {
            if (Schema::hasColumn('user_reports', 'reviewed_by')) {
                $table->dropForeign(['reviewed_by']);
                $table->dropColumn('reviewed_by');
            }

            if (Schema::hasColumn('user_reports', 'reviewed_at')) {
                $table->dropColumn('reviewed_at');
            }

            if (Schema::hasColumn('user_reports', 'admin_note')) {
                $table->dropColumn('admin_note');
            }
        });
    }
};
