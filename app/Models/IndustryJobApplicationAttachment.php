<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One file sent with a job application. Private like the CV (see ResumeStorage): it opens
 * only through a short-lived signed link.
 */
class IndustryJobApplicationAttachment extends Model
{
    protected $table = 'industry_job_application_attachments';

    protected $fillable = [
        'application_id',
        'path',
        'original_name',
        'mime_type',
        'size',
        'position',
    ];

    protected $casts = [
        'size' => 'integer',
        'position' => 'integer',
    ];

    public function application(): BelongsTo
    {
        return $this->belongsTo(IndustryJobApplication::class, 'application_id');
    }
}
