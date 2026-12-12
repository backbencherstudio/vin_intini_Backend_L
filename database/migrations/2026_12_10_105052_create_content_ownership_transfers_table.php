<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Who owned a group, company page or publication before it changed hands:
     * handed to the platform when its owner's account was deleted, or given to
     * a new owner by an admin.
     */
    public function up(): void
    {
        Schema::create('content_ownership_transfers', function (Blueprint $table) {
            $table->id();
            $table->string('ownable_type', 20); // group | company | publication
            $table->unsignedBigInteger('ownable_id');
            $table->unsignedBigInteger('from_user_id')->nullable();
            $table->string('from_name')->nullable(); // kept: the account may be anonymised
            $table->string('from_email')->nullable();
            $table->unsignedBigInteger('to_user_id')->nullable();
            $table->string('reason', 40); // account_deleted | admin_reassigned
            $table->text('note')->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['ownable_type', 'ownable_id']);
            $table->index('to_user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('content_ownership_transfers');
    }
};
