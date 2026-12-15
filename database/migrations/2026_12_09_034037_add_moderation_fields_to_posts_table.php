<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add reversible admin takedown (hide) metadata to posts.
     */
    public function up(): void
    {
        Schema::table('posts', function (Blueprint $table): void {
            $table->timestamp('hidden_at')->nullable()->after('total_comment');
            $table->foreignId('hidden_by')->nullable()->after('hidden_at')->constrained('users')->nullOnDelete();
            $table->string('hidden_reason', 1000)->nullable()->after('hidden_by');

            $table->index('hidden_at');
        });
    }

    public function down(): void
    {
        Schema::table('posts', function (Blueprint $table): void {
            $table->dropIndex(['hidden_at']);
            $table->dropConstrainedForeignId('hidden_by');
            $table->dropColumn(['hidden_at', 'hidden_reason']);
        });
    }
};
