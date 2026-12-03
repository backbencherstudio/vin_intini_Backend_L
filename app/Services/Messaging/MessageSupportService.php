<?php

declare(strict_types=1);

namespace App\Services\Messaging;

use App\Models\Conversation;
use App\Models\IndustryConversation;
use App\Models\IndustryMessage;
use App\Models\Message;
use App\Models\Subscription;
use App\Models\UserBlock;
use App\Models\UserReport;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

class MessageSupportService
{
    /**
     * Safe extensions allowed for chat file/media uploads.
     * Scriptable/active web formats (svg, html, js, php, exe, etc.) are excluded.
     *
     * @var list<string>
     */
    private const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'heic', 'heif'];

    private const AUDIO_EXTENSIONS = ['mp3', 'wav', 'ogg', 'm4a', 'aac', 'webm', 'opus', '3gp'];

    private const VIDEO_EXTENSIONS = ['mp4', 'mov', 'avi', 'mkv', 'webm'];

    private const ALLOWED_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'heic', 'heif',
        'mp3', 'wav', 'ogg', 'm4a', 'aac', 'webm', 'opus', '3gp',
        'mp4', 'mov', 'avi', 'mkv',
        'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'rtf',
        'zip', 'rar', '7z', 'tar', 'gz',
    ];

    /**
     * MIME types explicitly blocked even if disguised with a safe extension.
     *
     * @var list<string>
     */
    private const BLOCKED_MIMES = [
        'image/svg+xml',
        'text/html',
        'application/xhtml+xml',
        'application/javascript',
        'text/javascript',
        'application/x-httpd-php',
        'application/x-php',
        'text/x-php',
        'application/x-msdownload',
        'application/x-dosexec',
        'application/x-executable',
        'application/x-sh',
        'text/x-shellscript',
    ];

    /**
     * Validate an uploaded chat attachment against allowed extensions, blocked MIMEs,
     * and active content signatures.
     */
    public function validateUploadedFile(mixed $file, Closure $fail, ?string $expectedType = null): void
    {
        if (! $file instanceof UploadedFile) {
            return;
        }

        $extension = strtolower($file->getClientOriginalExtension());
        if ($extension === '' || ! in_array($extension, self::ALLOWED_EXTENSIONS, true)) {
            $fail('This file type is not supported in messaging.');

            return;
        }

        $typeAllowed = match ($expectedType) {
            'image' => self::IMAGE_EXTENSIONS,
            'video' => self::VIDEO_EXTENSIONS,
            'voice' => self::AUDIO_EXTENSIONS,
            default => null,
        };
        if ($typeAllowed !== null && ! in_array($extension, $typeAllowed, true)) {
            $fail("The uploaded file extension does not match the selected {$expectedType} message type.");

            return;
        }

        $mime = strtolower((string) ($file->getMimeType() ?: $file->getClientMimeType()));
        if (in_array($mime, self::BLOCKED_MIMES, true)) {
            $fail('Executable or active web files cannot be uploaded.');

            return;
        }

        $realPath = $file->getRealPath();
        if ($realPath && is_readable($realPath) && $extension !== 'txt') {
            $head = @file_get_contents($realPath, false, null, 0, 512);
            if (is_string($head)) {
                $trimmed = ltrim($head);
                if (
                    stripos($trimmed, '<svg') === 0
                    || stripos($trimmed, '<!doctype html') === 0
                    || stripos($trimmed, '<html') === 0
                    || stripos($trimmed, '<?php') === 0
                    || preg_match('/^<\?xml[^>]*>[\s\S]*<svg/i', $trimmed) === 1
                ) {
                    $fail('Potentially unsafe file content is not allowed.');
                }
            }
        }
    }

    public function isSingleEmoji(string $value): bool
    {
        return preg_match('/^(?:\p{Extended_Pictographic}(?:\p{Emoji_Modifier}|\x{FE0F}|\x{200D}\p{Extended_Pictographic}\p{Emoji_Modifier}?)*|[\x{1F1E6}-\x{1F1FF}]{2})$/u', $value) === 1;
    }

    /**
     * Build a per-emoji reaction summary with count and users.
     */
    public function reactionSummary(Collection $reactions): array
    {
        return $reactions
            ->groupBy('reaction')
            ->map(fn (Collection $items, string $reaction): array => [
                'reaction' => $reaction,
                'count' => $items->count(),
                'users' => $items
                    ->map(fn ($item): array => [
                        'id' => $item->user_id,
                        'name' => trim(($item->user?->first_name ?? '').' '.($item->user?->last_name ?? '')),
                    ])
                    ->values(),
            ])
            ->values()
            ->all();
    }

    public function isMediaFile(UploadedFile $file): bool
    {
        $mime = (string) $file->getMimeType();

        return str_contains($mime, 'audio') || str_contains($mime, 'video');
    }

    /**
     * Extract media duration using fast WAV header inspection with ffprobe fallback.
     */
    public function extractMediaDuration(UploadedFile $file): ?int
    {
        $path = $file->getRealPath();
        if ($path && file_exists($path)) {
            $fp = @fopen($path, 'rb');
            if ($fp) {
                $header = fread($fp, 12);
                if (strlen($header) === 12 && str_starts_with($header, 'RIFF') && substr($header, 8, 4) === 'WAVE') {
                    $byteRate = null;
                    $dataSize = null;
                    while (! feof($fp)) {
                        $chunkHeader = fread($fp, 8);
                        if (strlen($chunkHeader) < 8) {
                            break;
                        }
                        $chunkId = substr($chunkHeader, 0, 4);
                        $chunkSize = unpack('V', substr($chunkHeader, 4, 4))[1] ?? 0;
                        if ($chunkId === 'fmt ') {
                            $fmtData = fread($fp, $chunkSize);
                            if (strlen($fmtData) >= 12) {
                                $byteRate = unpack('V', substr($fmtData, 8, 4))[1] ?? null;
                            }
                        } elseif ($chunkId === 'data') {
                            $dataSize = $chunkSize;
                            break;
                        } else {
                            fseek($fp, $chunkSize, SEEK_CUR);
                        }
                    }
                    fclose($fp);
                    if ($byteRate && $dataSize) {
                        return (int) round($dataSize / $byteRate);
                    }
                } else {
                    fclose($fp);
                }
            }
        }

        if (! $path || ! function_exists('exec')) {
            return null;
        }

        $command = sprintf(
            'ffprobe -v error -show_entries format=duration -of default=noprint_wrappers=1:nokey=1 %s 2>&1',
            escapeshellarg($path)
        );

        @exec($command, $output, $status);

        if ($status !== 0 || ! isset($output[0]) || ! is_numeric(trim($output[0]))) {
            return null;
        }

        return (int) round((float) trim($output[0]));
    }

    public function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * Align the download filename extension with the stored file path when
     * an upload (e.g., raster image) was re-encoded on disk.
     */
    public function resolveDownloadFilename(?string $fileName, string $filePath): string
    {
        $downloadName = $fileName ?: basename($filePath);
        $storedExt = strtolower((string) pathinfo($filePath, PATHINFO_EXTENSION));
        $nameExt = strtolower((string) pathinfo($downloadName, PATHINFO_EXTENSION));

        if ($storedExt !== '' && $nameExt !== $storedExt) {
            $base = pathinfo($downloadName, PATHINFO_FILENAME) ?: basename($filePath, '.'.$storedExt);

            return "{$base}.{$storedExt}";
        }

        return $downloadName;
    }

    public function userHasActiveSubscription(int $userId): bool
    {
        return Subscription::where('user_id', $userId)
            ->whereIn('status', ['active', 'trialing'])
            ->exists();
    }

    /**
     * Check whether either user has blocked the other.
     */
    public function isBlockedBetween(int $userAId, int $userBId): bool
    {
        return UserBlock::isBlockedBetween($userAId, $userBId);
    }

    /**
     * Resolve mutual block status and whether $viewerId initiated the block in a single query.
     *
     * @return array{is_blocked: bool, blocked_by_me: bool}
     */
    public function blockPairStatus(int $viewerId, int $otherUserId): array
    {
        if ($viewerId <= 0 || $otherUserId <= 0 || $viewerId === $otherUserId) {
            return ['is_blocked' => false, 'blocked_by_me' => false];
        }

        $blockerIds = UserBlock::query()
            ->where(function ($q) use ($viewerId, $otherUserId): void {
                $q->where('blocker_id', $viewerId)->where('blocked_id', $otherUserId)
                    ->orWhere(function ($q) use ($viewerId, $otherUserId): void {
                        $q->where('blocker_id', $otherUserId)->where('blocked_id', $viewerId);
                    });
            })
            ->pluck('blocker_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return [
            'is_blocked' => $blockerIds !== [],
            'blocked_by_me' => in_array($viewerId, $blockerIds, true),
        ];
    }

    /**
     * Delete a deleted message's attachment from public storage unless an active
     * moderation report still needs it as evidence.
     */
    public function purgeStoredAttachment(Message|IndustryMessage $message, bool $respectActiveReports = true): void
    {
        if (! $message->file_path) {
            return;
        }

        if ($respectActiveReports) {
            $reportType = $message instanceof IndustryMessage
                ? UserReport::TYPE_INDUSTRY_MESSAGE
                : UserReport::TYPE_MESSAGE;

            $hasOpenReport = UserReport::query()
                ->where('reportable_type', $reportType)
                ->where('reportable_id', $message->id)
                ->whereIn('status', [UserReport::STATUS_PENDING, UserReport::STATUS_REVIEWED])
                ->exists();

            if ($hasOpenReport) {
                return;
            }
        }

        Storage::disk('public')->delete($message->file_path);

        $message->timestamps = false;
        $message->forceFill(['file_path' => null])->saveQuietly();
        $message->timestamps = true;
    }

    /**
     * Delete stored attachments for messages cleared by both sides of a conversation,
     * since neither participant can ever view or download them again.
     */
    public function purgeClearedConversationAttachments(Conversation|IndustryConversation $conversation): void
    {
        if ($conversation instanceof Conversation) {
            $clearedA = $conversation->user_1_cleared_message_id;
            $clearedB = $conversation->user_2_cleared_message_id;
            $reportType = UserReport::TYPE_MESSAGE;
            $query = Message::withTrashed()->where('conversation_id', $conversation->id);
        } else {
            $clearedA = $conversation->industry_cleared_message_id;
            $clearedB = $conversation->user_cleared_message_id;
            $reportType = UserReport::TYPE_INDUSTRY_MESSAGE;
            $query = IndustryMessage::withTrashed()->where('industry_conversation_id', $conversation->id);
        }

        if (! $clearedA || ! $clearedB) {
            return;
        }

        $cutoffId = min((int) $clearedA, (int) $clearedB);
        $candidates = $query
            ->where('id', '<=', $cutoffId)
            ->whereNotNull('file_path')
            ->get(['id', 'file_path']);

        if ($candidates->isEmpty()) {
            return;
        }

        $protectedIds = UserReport::query()
            ->where('reportable_type', $reportType)
            ->whereIn('reportable_id', $candidates->pluck('id'))
            ->whereIn('status', [UserReport::STATUS_PENDING, UserReport::STATUS_REVIEWED])
            ->pluck('reportable_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        $removable = $candidates->reject(fn ($msg): bool => in_array((int) $msg->id, $protectedIds, true));
        if ($removable->isEmpty()) {
            return;
        }

        $paths = $removable->pluck('file_path')->filter()->values()->all();
        if ($paths !== []) {
            Storage::disk('public')->delete($paths);
        }

        $removableIds = $removable->pluck('id')->all();
        if ($conversation instanceof Conversation) {
            Message::withTrashed()->whereIn('id', $removableIds)->update(['file_path' => null]);
        } else {
            IndustryMessage::withTrashed()->whereIn('id', $removableIds)->update(['file_path' => null]);
        }
    }
}
