<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every file sent with a job application (client feedback 2027-01-02: a resume and a CV,
 * and more). The first file is also kept in industry_job_applications.resume_path, so
 * older clients and applications from before this keep working unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('industry_job_application_attachments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('application_id')
                ->constrained('industry_job_applications')
                ->cascadeOnDelete();
            $table->string('path');
            $table->string('original_name');
            $table->string('mime_type', 120)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->index(['application_id', 'position'], 'job_app_attachments_app_position_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('industry_job_application_attachments');
    }
};
