<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change of owner for a group, company page or publication.
 *
 * @property string $ownable_type group|company|publication
 */
class ContentOwnershipTransfer extends Model
{
    public const UPDATED_AT = null;

    public const TYPES = ['group', 'company', 'publication'];

    public const REASON_ACCOUNT_DELETED = 'account_deleted';

    public const REASON_ADMIN_REASSIGNED = 'admin_reassigned';

    protected $fillable = [
        'ownable_type',
        'ownable_id',
        'from_user_id',
        'from_name',
        'from_email',
        'to_user_id',
        'reason',
        'note',
        'actor_id',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }

    public function toUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'to_user_id')->withTrashed();
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id')->withTrashed();
    }
}
