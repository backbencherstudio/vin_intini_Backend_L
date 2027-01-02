<?php

declare(strict_types=1);

namespace App\Models;

use App\Notifications\OfferAnnouncementNotification;
use Database\Factories\MemberEmailFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An email an admin sent to members from Dashboard > Member Emails. Bulk email has a
 * daily limit, so a large send can take several days: status stays "sending" and
 * next_batch_at says when the next part goes out.
 */
class MemberEmail extends Model
{
    /** @use HasFactory<MemberEmailFactory> */
    use HasFactory;

    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'sent_by',
        'subject',
        'heading',
        'message',
        'button_label',
        'button_url',
        'status',
        'recipient_count',
        'sent_count',
        'next_batch_at',
        'finished_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sent_by' => 'integer',
            'recipient_count' => 'integer',
            'sent_count' => 'integer',
            'next_batch_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(MemberEmailRecipient::class);
    }

    public function toNotification(): OfferAnnouncementNotification
    {
        return new OfferAnnouncementNotification(
            $this->subject,
            $this->heading,
            $this->message,
            $this->button_label,
            $this->button_url,
        );
    }
}
