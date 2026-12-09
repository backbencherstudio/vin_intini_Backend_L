<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserReport extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_REVIEWED = 'reviewed';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_DISMISSED = 'dismissed';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_REVIEWED,
        self::STATUS_RESOLVED,
        self::STATUS_DISMISSED,
    ];

    /** Statuses of reports still waiting for a moderator decision. */
    public const OPEN_STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_REVIEWED,
    ];

    public const TYPE_USER = 'user';

    public const TYPE_POST = 'post';

    public const TYPE_JOB = 'job';

    public const TYPE_PRODUCT = 'product';

    public const TYPE_PUBLICATION = 'publication';

    public const TYPE_INDUSTRY = 'industry';

    public const TYPE_MESSAGE = 'message';

    public const TYPE_INDUSTRY_MESSAGE = 'industry_message';

    public const REPORTABLE_TYPES = [
        self::TYPE_USER,
        self::TYPE_POST,
        self::TYPE_JOB,
        self::TYPE_PRODUCT,
        self::TYPE_PUBLICATION,
        self::TYPE_INDUSTRY,
        self::TYPE_MESSAGE,
        self::TYPE_INDUSTRY_MESSAGE,
    ];

    public const REPORTABLE_LABELS = [
        self::TYPE_USER => 'User Profile',
        self::TYPE_POST => 'Post',
        self::TYPE_JOB => 'Job Posting',
        self::TYPE_PRODUCT => 'Product',
        self::TYPE_PUBLICATION => 'Publication',
        self::TYPE_INDUSTRY => 'Company / Industry',
        self::TYPE_MESSAGE => 'Direct Message',
        self::TYPE_INDUSTRY_MESSAGE => 'Company Message',
    ];

    public const ACTION_NONE = 'none';

    public const ACTION_REMOVE_CONTENT = 'remove_content';

    public const ACTION_SUSPEND_OWNER = 'suspend_owner';

    public const ACTION_REMOVE_AND_SUSPEND = 'remove_content_and_suspend_owner';

    public const MODERATION_ACTIONS = [
        self::ACTION_NONE,
        self::ACTION_REMOVE_CONTENT,
        self::ACTION_SUSPEND_OWNER,
        self::ACTION_REMOVE_AND_SUSPEND,
    ];

    public const REASON_LABELS = [
        'spam' => 'Spam / Unsolicited',
        'harassment' => 'Harassment / Abuse',
        'inappropriate' => 'Inappropriate Content',
        'scam' => 'Scam / Fraud',
        'impersonation' => 'Fake Profile / Impersonation',
        'misinformation' => 'Misleading / False Info',
        'copyright' => 'Copyright / Plagiarism',
        'hate_speech' => 'Hate Speech / Discrimination',
        'other' => 'Other',
    ];

    protected $fillable = [
        'reporter_id',
        'reported_user_id',
        'reportable_type',
        'reportable_id',
        'conversation_id',
        'industry_conversation_id',
        'reason',
        'details',
        'status',
        'moderation_action',
        'admin_note',
        'reviewed_by',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'reporter_id' => 'integer',
            'reported_user_id' => 'integer',
            'reportable_id' => 'integer',
            'conversation_id' => 'integer',
            'industry_conversation_id' => 'integer',
            'reviewed_by' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }

    public function reportedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_user_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function industryConversation(): BelongsTo
    {
        return $this->belongsTo(IndustryConversation::class);
    }
}
