<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A reset link an admin sends stays valid longer than the 15 minutes a member
 * gets after typing their own one-time code, so each row now carries its own
 * expiry. Rows without one keep the 15-minute rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('password_reset_tokens', function (Blueprint $table): void {
            $table->timestamp('expires_at')->nullable()->after('created_at');
        });
    }

    public function down(): void
    {
        Schema::table('password_reset_tokens', function (Blueprint $table): void {
            $table->dropColumn('expires_at');
        });
    }
};
