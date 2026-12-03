<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class IndustryConversation extends Model
{
    protected $fillable = [
        'industry_id',
        'user_id',
        'last_message_id',
        'industry_last_read_at',
        'user_last_read_at',
        'industry_last_read_message_id',
        'user_last_read_message_id',
        'industry_archived_at',
        'user_archived_at',
        'industry_deleted_at',
        'user_deleted_at',
        'industry_cleared_message_id',
        'user_cleared_message_id',
    ];

    protected function casts(): array
    {
        return [
            'industry_last_read_at' => 'datetime',
            'user_last_read_at' => 'datetime',
            'industry_last_read_message_id' => 'integer',
            'user_last_read_message_id' => 'integer',
            'industry_archived_at' => 'datetime',
            'user_archived_at' => 'datetime',
            'industry_deleted_at' => 'datetime',
            'user_deleted_at' => 'datetime',
            'industry_cleared_message_id' => 'integer',
            'user_cleared_message_id' => 'integer',
        ];
    }

    public function industry(): BelongsTo
    {
        return $this->belongsTo(Industry::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(IndustryMessage::class, 'industry_conversation_id');
    }

    public function lastMessage(): BelongsTo
    {
        return $this->belongsTo(IndustryMessage::class, 'last_message_id');
    }

    public function visibleMessagesForIndustry(): HasMany
    {
        return $this->messages()
            ->when(
                $this->industry_cleared_message_id,
                fn (Builder $q, int $clearedId) => $q->where('industry_messages.id', '>', $clearedId)
            );
    }

    public function visibleMessagesForUser(): HasMany
    {
        return $this->messages()
            ->when(
                $this->user_cleared_message_id,
                fn (Builder $q, int $clearedId) => $q->where('industry_messages.id', '>', $clearedId)
            );
    }

    public function unreadCountForIndustry(bool $includeArchived = false): int
    {
        if (! $includeArchived && $this->isArchivedForIndustry()) {
            return 0;
        }

        return $this->visibleMessagesForIndustry()
            ->where('sender_type', '!=', 'industry')
            ->when(
                $this->industry_last_read_message_id !== null,
                fn ($q) => $q->where('industry_messages.id', '>', $this->industry_last_read_message_id),
                fn ($q) => $q->when($this->industry_last_read_at, fn ($q) => $q->where('created_at', '>', $this->industry_last_read_at))
            )
            ->count();
    }

    public function unreadCountForUser(bool $includeArchived = false): int
    {
        if (! $includeArchived && $this->isArchivedForUser()) {
            return 0;
        }

        return $this->visibleMessagesForUser()
            ->where('sender_type', 'industry')
            ->when(
                $this->user_last_read_message_id !== null,
                fn ($q) => $q->where('industry_messages.id', '>', $this->user_last_read_message_id),
                fn ($q) => $q->when($this->user_last_read_at, fn ($q) => $q->where('created_at', '>', $this->user_last_read_at))
            )
            ->count();
    }

    public function isMessageSeenByOther(IndustryMessage $message, bool $viewerIsIndustryOwner): bool
    {
        $isMine = $viewerIsIndustryOwner
            ? $message->sender_type === 'industry'
            : $message->sender_type === 'user';

        if (! $isMine) {
            return false;
        }

        $otherLastReadMsgId = $viewerIsIndustryOwner
            ? $this->user_last_read_message_id
            : $this->industry_last_read_message_id;

        if ($otherLastReadMsgId !== null) {
            return $message->id <= $otherLastReadMsgId;
        }

        $otherLastReadAt = $viewerIsIndustryOwner
            ? $this->user_last_read_at
            : $this->industry_last_read_at;

        return $otherLastReadAt !== null && $message->created_at !== null && $message->created_at->lte($otherLastReadAt);
    }

    public function markAsReadForIndustry(): ?int
    {
        $latestMessageId = (int) ($this->messages()->max('id') ?? 0);
        $this->industry_last_read_at = now();
        $this->industry_last_read_message_id = max((int) ($this->industry_last_read_message_id ?? 0), $latestMessageId);
        $this->saveWithoutTouchingTimestamps();

        return $latestMessageId > 0 ? $latestMessageId : null;
    }

    public function markAsReadForUser(): ?int
    {
        $latestMessageId = (int) ($this->messages()->max('id') ?? 0);
        $this->user_last_read_at = now();
        $this->user_last_read_message_id = max((int) ($this->user_last_read_message_id ?? 0), $latestMessageId);
        $this->saveWithoutTouchingTimestamps();

        return $latestMessageId > 0 ? $latestMessageId : null;
    }

    public function markAsUnreadForIndustry(): void
    {
        $this->industry_last_read_at = null;
        $this->industry_last_read_message_id = null;
        $this->saveWithoutTouchingTimestamps();
    }

    public function markAsUnreadForUser(): void
    {
        $this->user_last_read_at = null;
        $this->user_last_read_message_id = null;
        $this->saveWithoutTouchingTimestamps();
    }

    public function archiveForIndustry(): void
    {
        $this->industry_archived_at = now();
        $this->saveWithoutTouchingTimestamps();
    }

    public function unarchiveForIndustry(): void
    {
        $this->industry_archived_at = null;
        $this->saveWithoutTouchingTimestamps();
    }

    public function isArchivedForIndustry(): bool
    {
        return $this->industry_archived_at !== null;
    }

    public function archiveForUser(): void
    {
        $this->user_archived_at = now();
        $this->saveWithoutTouchingTimestamps();
    }

    public function unarchiveForUser(): void
    {
        $this->user_archived_at = null;
        $this->saveWithoutTouchingTimestamps();
    }

    public function isArchivedForUser(): bool
    {
        return $this->user_archived_at !== null;
    }

    public function deleteForIndustry(): void
    {
        $this->industry_deleted_at = now();
        $this->industry_cleared_message_id = $this->messages()->max('id');
        $this->saveWithoutTouchingTimestamps();
    }

    public function deleteForUser(): void
    {
        $this->user_deleted_at = now();
        $this->user_cleared_message_id = $this->messages()->max('id');
        $this->saveWithoutTouchingTimestamps();
    }

    public function restoreForIndustry(): void
    {
        $this->industry_deleted_at = null;
        if ($this->isDirty()) {
            $this->saveWithoutTouchingTimestamps();
        }
    }

    public function restoreForUser(): void
    {
        $this->user_deleted_at = null;
        if ($this->isDirty()) {
            $this->saveWithoutTouchingTimestamps();
        }
    }

    public function isDeletedForIndustry(): bool
    {
        return $this->industry_deleted_at !== null;
    }

    public function isDeletedForUser(): bool
    {
        return $this->user_deleted_at !== null;
    }

    protected function saveWithoutTouchingTimestamps(): void
    {
        $this->timestamps = false;
        $this->save();
        $this->timestamps = true;
    }

    public function scopeForIndustry(Builder $query, int $industryId): Builder
    {
        return $query->where('industry_id', $industryId);
    }

    public function scopeForUser(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    public function scopeNotDeletedForIndustry(Builder $query): Builder
    {
        return $query->whereNull('industry_deleted_at');
    }

    public function scopeNotDeletedForUser(Builder $query): Builder
    {
        return $query->whereNull('user_deleted_at');
    }

    public function scopeNotArchivedForIndustry(Builder $query): Builder
    {
        return $query->whereNull('industry_archived_at');
    }

    public function scopeNotArchivedForUser(Builder $query): Builder
    {
        return $query->whereNull('user_archived_at');
    }

    public function scopeArchivedOnlyForIndustry(Builder $query): Builder
    {
        return $query->whereNotNull('industry_archived_at');
    }

    public function scopeArchivedOnlyForUser(Builder $query): Builder
    {
        return $query->whereNotNull('user_archived_at');
    }

    public static function between(int $industryId, int $userId): self
    {
        return static::createOrFirst([
            'industry_id' => $industryId,
            'user_id' => $userId,
        ]);
    }

    /**
     * @return array<int, int>
     */
    public static function unreadCountsForIndustry(int $industryId, bool $includeArchived = false): array
    {
        return DB::table('industry_messages')
            ->join('industry_conversations', 'industry_messages.industry_conversation_id', '=', 'industry_conversations.id')
            ->whereNull('industry_messages.deleted_at')
            ->where('industry_conversations.industry_id', $industryId)
            ->whereNull('industry_conversations.industry_deleted_at')
            ->when(! $includeArchived, fn ($q) => $q->whereNull('industry_conversations.industry_archived_at'))
            ->where('industry_messages.sender_type', '!=', 'industry')
            ->where(function ($q): void {
                $q->where(function ($q): void {
                    $q->whereNotNull('industry_conversations.industry_last_read_message_id')
                        ->whereColumn('industry_messages.id', '>', 'industry_conversations.industry_last_read_message_id');
                })->orWhere(function ($q): void {
                    $q->whereNull('industry_conversations.industry_last_read_message_id')
                        ->where(function ($q): void {
                            $q->whereColumn('industry_messages.created_at', '>', 'industry_conversations.industry_last_read_at')
                                ->orWhereNull('industry_conversations.industry_last_read_at');
                        });
                });
            })
            ->where(function ($q): void {
                $q->whereNull('industry_conversations.industry_cleared_message_id')
                    ->orWhereColumn('industry_messages.id', '>', 'industry_conversations.industry_cleared_message_id');
            })
            ->groupBy('industry_messages.industry_conversation_id')
            ->selectRaw('COUNT(*) as count, industry_messages.industry_conversation_id')
            ->pluck('count', 'industry_messages.industry_conversation_id')
            ->map(fn ($count): int => (int) $count)
            ->toArray();
    }

    /**
     * @return array<int, int>
     */
    public static function unreadCountsForUser(int $userId, bool $includeArchived = false): array
    {
        return DB::table('industry_messages')
            ->join('industry_conversations', 'industry_messages.industry_conversation_id', '=', 'industry_conversations.id')
            ->whereNull('industry_messages.deleted_at')
            ->where('industry_conversations.user_id', $userId)
            ->whereNull('industry_conversations.user_deleted_at')
            ->when(! $includeArchived, fn ($q) => $q->whereNull('industry_conversations.user_archived_at'))
            ->where('industry_messages.sender_type', 'industry')
            ->where(function ($q): void {
                $q->where(function ($q): void {
                    $q->whereNotNull('industry_conversations.user_last_read_message_id')
                        ->whereColumn('industry_messages.id', '>', 'industry_conversations.user_last_read_message_id');
                })->orWhere(function ($q): void {
                    $q->whereNull('industry_conversations.user_last_read_message_id')
                        ->where(function ($q): void {
                            $q->whereColumn('industry_messages.created_at', '>', 'industry_conversations.user_last_read_at')
                                ->orWhereNull('industry_conversations.user_last_read_at');
                        });
                });
            })
            ->where(function ($q): void {
                $q->whereNull('industry_conversations.user_cleared_message_id')
                    ->orWhereColumn('industry_messages.id', '>', 'industry_conversations.user_cleared_message_id');
            })
            ->groupBy('industry_messages.industry_conversation_id')
            ->selectRaw('COUNT(*) as count, industry_messages.industry_conversation_id')
            ->pluck('count', 'industry_messages.industry_conversation_id')
            ->map(fn ($count): int => (int) $count)
            ->toArray();
    }

    public static function unreadSummaryForIndustry(int $industryId): array
    {
        $counts = static::unreadCountsForIndustry($industryId);

        return [
            'unread_conversation_count' => count(array_filter($counts)),
            'total_unread_messages' => (int) array_sum($counts),
        ];
    }

    public static function unreadSummaryForUser(int $userId): array
    {
        $counts = static::unreadCountsForUser($userId);

        return [
            'unread_conversation_count' => count(array_filter($counts)),
            'total_unread_messages' => (int) array_sum($counts),
        ];
    }
}
