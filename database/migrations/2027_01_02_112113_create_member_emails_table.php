<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Emails an admin sent to members (Dashboard > Member Emails), and who received each,
     * so admins can see what went out, when, by whom and to how many.
     */
    public function up(): void
    {
        Schema::create('member_emails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('subject', 150);
            $table->string('heading', 150);
            $table->text('message');
            $table->string('button_label', 40)->nullable();
            $table->string('button_url', 500)->nullable();
            $table->string('status', 20)->default('sending');
            $table->unsignedInteger('recipient_count')->default(0);
            $table->unsignedInteger('sent_count')->default(0);
            $table->timestamp('next_batch_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('member_email_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('member_email_id')->constrained('member_emails')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamp('sent_at');

            $table->unique(['member_email_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_email_recipients');
        Schema::dropIfExists('member_emails');
    }
};
