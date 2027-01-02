<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One member an admin's email went to. It also keeps a send that runs over several days,
 * or is retried, from emailing anyone twice.
 */
class MemberEmailRecipient extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'member_email_id',
        'user_id',
        'sent_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'member_email_id' => 'integer',
            'user_id' => 'integer',
            'sent_at' => 'datetime',
        ];
    }

    public function memberEmail(): BelongsTo
    {
        return $this->belongsTo(MemberEmail::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
