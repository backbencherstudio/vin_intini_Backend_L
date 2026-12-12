<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A closed account is anonymised, not erased, once its grace period ends.
     * purged_at marks that it happened; the row stays so messages, payments
     * and moderation history that other people rely on keep their owner.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('purged_at')->nullable()->after('deleted_at');
            $table->index('purged_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['purged_at']);
            $table->dropColumn('purged_at');
        });
    }
};
