<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->unsignedBigInteger('user_1_last_read_message_id')->nullable()->after('user_2_last_read_at');
            $table->unsignedBigInteger('user_2_last_read_message_id')->nullable()->after('user_1_last_read_message_id');
        });

        Schema::table('industry_conversations', function (Blueprint $table) {
            $table->unsignedBigInteger('industry_last_read_message_id')->nullable()->after('user_last_read_at');
            $table->unsignedBigInteger('user_last_read_message_id')->nullable()->after('industry_last_read_message_id');
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->index(['conversation_id', 'deleted_at', 'id'], 'messages_conv_deleted_id_idx');
            $table->index(['conversation_id', 'sender_id', 'created_at'], 'messages_conv_sender_created_idx');
        });

        Schema::table('industry_messages', function (Blueprint $table) {
            $table->index(['industry_conversation_id', 'deleted_at', 'id'], 'ind_messages_conv_deleted_id_idx');
            $table->index(['industry_conversation_id', 'sender_type', 'created_at'], 'ind_messages_conv_sender_created_idx');
        });

        Schema::create('user_blocks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('blocker_id');
            $table->unsignedBigInteger('blocked_id');
            $table->timestamps();

            $table->unique(['blocker_id', 'blocked_id']);
            $table->index('blocked_id');
            $table->foreign('blocker_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('blocked_id')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('user_reports', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('reporter_id');
            $table->unsignedBigInteger('reported_user_id');
            $table->unsignedBigInteger('conversation_id')->nullable();
            $table->unsignedBigInteger('industry_conversation_id')->nullable();
            $table->string('reason', 50);
            $table->text('details')->nullable();
            $table->string('status', 30)->default('pending');
            $table->timestamps();

            $table->index(['reported_user_id', 'status']);
            $table->index('reporter_id');
            $table->foreign('reporter_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('reported_user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('conversation_id')->references('id')->on('conversations')->nullOnDelete();
            $table->foreign('industry_conversation_id')->references('id')->on('industry_conversations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_reports');
        Schema::dropIfExists('user_blocks');

        Schema::table('industry_messages', function (Blueprint $table) {
            $table->dropIndex('ind_messages_conv_deleted_id_idx');
            $table->dropIndex('ind_messages_conv_sender_created_idx');
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->dropIndex('messages_conv_deleted_id_idx');
            $table->dropIndex('messages_conv_sender_created_idx');
        });

        Schema::table('industry_conversations', function (Blueprint $table) {
            $table->dropColumn(['industry_last_read_message_id', 'user_last_read_message_id']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn(['user_1_last_read_message_id', 'user_2_last_read_message_id']);
        });
    }
};
