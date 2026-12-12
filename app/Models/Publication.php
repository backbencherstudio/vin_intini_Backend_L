<?php

namespace App\Models;

use App\Enums\AdCampaignStatus;
use App\Services\Advertising\BoostSettingService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * @property-read string|null $attachment_url
 * @property-read string|null $file_extension
 */
class Publication extends Model
{
    use HasFactory, SoftDeletes;

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_COMPLETE = 'complete';

    public const STATUS_SEEKING_PEER_REVIEW = 'seeking_peer_review';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public const STATUS_DRAFT = 'draft';

    public const LIVE_STATUSES = [
        self::STATUS_PUBLISHED,
        self::STATUS_COMPLETE,
        self::STATUS_SEEKING_PEER_REVIEW,
        self::STATUS_ACTIVE,
    ];

    public const ALLOWED_STATUSES = [
        self::STATUS_PUBLISHED,
        self::STATUS_COMPLETE,
        self::STATUS_SEEKING_PEER_REVIEW,
        self::STATUS_ACTIVE,
        self::STATUS_INACTIVE,
        self::STATUS_DRAFT,
    ];

    public const TYPE_ACADEMIC_JOURNALS = 'academic_peer_reviewed_journals';

    public const TYPE_CASE_STUDIES = 'case_studies_clinical_publications';

    public const TYPE_GOVERNMENT_REPORTS = 'government_institutional_reports';

    public const TYPE_POPULAR_MEDIA = 'popular_news_magazines_tertiary_overviews';

    public const TYPE_STUDENT_RESEARCH = 'student_research_papers';

    public const TYPE_PROFESSIONAL = 'professional';

    public const TYPE_UNIVERSITY = 'university';

    public const TYPE_FREELANCE = 'freelance';

    public const TYPE_OTHER = 'other';

    public const ALLOWED_PUBLICATION_TYPES = [
        self::TYPE_ACADEMIC_JOURNALS,
        self::TYPE_CASE_STUDIES,
        self::TYPE_STUDENT_RESEARCH,
        self::TYPE_GOVERNMENT_REPORTS,
        self::TYPE_POPULAR_MEDIA,
        self::TYPE_PROFESSIONAL,
        self::TYPE_UNIVERSITY,
        self::TYPE_FREELANCE,
        self::TYPE_OTHER,
    ];

    public static function normalizePublicationTypeInput(?string $type): ?string
    {
        if ($type === null) {
            return null;
        }

        $trimmed = trim($type);
        if ($trimmed === '') {
            return null;
        }

        $token = strtolower((string) preg_replace('/[^a-z0-9]+/i', '_', $trimmed));
        $token = trim($token, '_');

        return match ($token) {
            'academic_peer_reviewed_journals',
            'academic_peer_reviewed_journal',
            'academic_peer_review_journal',
            'academic_peer_review_journals',
            'academic_journals',
            'peer_reviewed_journals',
            'peer_reviewed_journal',
            'peer_review_journal' => self::TYPE_ACADEMIC_JOURNALS,
            'case_studies_clinical_publications',
            'case_study_clinical_publication',
            'case_studies',
            'clinical_publications',
            'clinical_publication' => self::TYPE_CASE_STUDIES,
            'student_research_papers',
            'student_research_paper',
            'student_research' => self::TYPE_STUDENT_RESEARCH,
            'government_institutional_reports',
            'government_or_institutional_report',
            'government_institutional_report',
            'government_reports',
            'institutional_reports' => self::TYPE_GOVERNMENT_REPORTS,
            'popular_news_magazines_tertiary_overviews',
            'popular_news_magazine_tertiary_overview',
            'popular_news',
            'magazines',
            'tertiary_overviews',
            'tertiary_overview' => self::TYPE_POPULAR_MEDIA,
            'professional', 'professional_publications' => self::TYPE_PROFESSIONAL,
            'university', 'university_publications' => self::TYPE_UNIVERSITY,
            'freelance', 'freelance_publications' => self::TYPE_FREELANCE,
            'other', 'other_publications' => self::TYPE_OTHER,
            default => $token,
        };
    }

    public static function publicationTypeLabel(?string $type): string
    {
        return match (static::normalizePublicationTypeInput($type)) {
            self::TYPE_ACADEMIC_JOURNALS => 'Academic/Peer-Reviewed Journal',
            self::TYPE_CASE_STUDIES => 'Case Study / Clinical Publication',
            self::TYPE_STUDENT_RESEARCH => 'Student Research / Paper',
            self::TYPE_GOVERNMENT_REPORTS => 'Government or Institutional Report',
            self::TYPE_POPULAR_MEDIA => 'Popular News, Magazine, Tertiary Overview',
            self::TYPE_PROFESSIONAL => 'Professional Publications',
            self::TYPE_UNIVERSITY => 'University Publications',
            self::TYPE_FREELANCE => 'Freelance Publications',
            self::TYPE_OTHER => 'Other Publications',
            default => $type ? ucwords(str_replace('_', ' ', (string) $type)) : 'Research',
        };
    }

    /**
     * Parse any single string, comma-delimited string, JSON array, or PHP array into unique non-empty focus items.
     *
     * @return list<string>
     */
    public static function normalizeFocusList(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        $candidates = [];
        if (is_array($value)) {
            $candidates = $value;
        } elseif (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return [];
            }

            if (str_starts_with($trimmed, '[')) {
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded)) {
                    $candidates = $decoded;
                }
            }

            if ($candidates === []) {
                $candidates = str_contains($trimmed, ',') ? explode(',', $trimmed) : [$trimmed];
            }
        } else {
            return [];
        }

        $unique = [];
        $seenLower = [];
        foreach ($candidates as $item) {
            $clean = trim((string) $item);
            if ($clean === '') {
                continue;
            }
            $lower = strtolower($clean);
            if (isset($seenLower[$lower])) {
                continue;
            }
            $seenLower[$lower] = true;
            $unique[] = $clean;
        }

        return $unique;
    }

    public static function encodeFocusStorage(mixed $value): ?string
    {
        $list = static::normalizeFocusList($value);
        if ($list === []) {
            return null;
        }

        if (count($list) === 1) {
            return $list[0];
        }

        return json_encode($list, JSON_UNESCAPED_UNICODE) ?: implode(', ', $list);
    }

    /**
     * @return list<string>
     */
    public static function extractFocusList(mixed $stored): array
    {
        return static::normalizeFocusList($stored);
    }

    public static function formatFocusDisplay(mixed $stored): ?string
    {
        $list = static::extractFocusList($stored);

        return $list === [] ? null : implode(', ', $list);
    }

    /**
     * @param  array<int, string>  $focuses
     */
    public function scopeWhereMatchesAnyFocus(Builder $query, array $focuses): Builder
    {
        $cleanFocuses = static::normalizeFocusList($focuses);
        if ($cleanFocuses === []) {
            return $query;
        }

        return $query->where(function (Builder $q) use ($cleanFocuses): void {
            foreach ($cleanFocuses as $focus) {
                $lower = strtolower($focus);
                $escapedJson = strtolower(trim((string) json_encode($focus, JSON_UNESCAPED_UNICODE), '"'));
                $escapedLike = addcslashes($escapedJson, '%_\\');

                $q->orWhereRaw('LOWER(COALESCE(publication_focus, \'\')) = ?', [$lower])
                    ->orWhereRaw('LOWER(COALESCE(publication_focus, \'\')) LIKE ?', ['%"'.$escapedLike.'"%']);
            }
        });
    }

    public static function normalizeStatusInput(?string $status): ?string
    {
        if ($status === null) {
            return null;
        }

        $trimmed = trim($status);
        if ($trimmed === '') {
            return null;
        }

        $token = strtolower(str_replace([' ', '-'], '_', $trimmed));

        return match ($token) {
            'published', 'publish' => self::STATUS_PUBLISHED,
            'complete', 'completed' => self::STATUS_COMPLETE,
            'seeking_peer_review', 'peer_review' => self::STATUS_SEEKING_PEER_REVIEW,
            'active' => self::STATUS_ACTIVE,
            'inactive' => self::STATUS_INACTIVE,
            'draft' => self::STATUS_DRAFT,
            default => $token,
        };
    }

    public static function statusLabel(?string $status): string
    {
        return match (static::normalizeStatusInput($status)) {
            self::STATUS_PUBLISHED, self::STATUS_ACTIVE => 'Published',
            self::STATUS_COMPLETE => 'Complete',
            self::STATUS_SEEKING_PEER_REVIEW => 'Seeking Peer Review',
            self::STATUS_INACTIVE => 'Inactive',
            self::STATUS_DRAFT => 'Draft',
            default => ucfirst((string) $status),
        };
    }

    protected $fillable = [
        'publication_id',
        'creator_id',
        'industry_id',
        'network_type',
        'publication_type',
        'publication_focus',
        'title',
        'slug',
        'authors',
        'abstract',
        'website_url',
        'attachment',
        'information_confirmed',
        'status',
        'is_new_release',
        'new_release_expires_at',
        'is_boosted',
        'boosted_at',
        'boost_expires_at',
        'boost_score',
        'impressions_count',
        'clicks_count',
        'views_count',
        'unique_views_count',
        'likes_count',
    ];

    protected static function booted(): void
    {
        static::creating(function (Publication $publication): void {
            if (empty($publication->publication_id)) {
                $seedId = (int) ($publication->industry_id ?: ($publication->creator_id ?: 1));
                $publication->publication_id = static::generateUniquePublicationId($seedId);
            }

            if (! isset($publication->attributes['is_new_release']) || $publication->is_new_release === null) {
                try {
                    $newReleaseHours = app(BoostSettingService::class)->getNewReleaseHours();
                } catch (\Throwable) {
                    $newReleaseHours = (int) config('boosting.new_release_hours', 24);
                }
                if (in_array($publication->status ?? self::STATUS_PUBLISHED, self::LIVE_STATUSES, true) && $newReleaseHours > 0) {
                    $publication->is_new_release = true;
                    $publication->new_release_expires_at = now()->addHours($newReleaseHours);
                }
            }
        });

        static::updating(function (Publication $publication): void {
            if ($publication->isDirty('status') && in_array($publication->status, self::LIVE_STATUSES, true) && empty($publication->new_release_expires_at)) {
                try {
                    $newReleaseHours = app(BoostSettingService::class)->getNewReleaseHours();
                } catch (\Throwable) {
                    $newReleaseHours = (int) config('boosting.new_release_hours', 24);
                }
                if ($newReleaseHours > 0) {
                    $publication->is_new_release = true;
                    $publication->new_release_expires_at = now()->addHours($newReleaseHours);
                }
            }
        });
    }

    /**
     * Generate an scoped unique publication ID without database looping.
     * Incorporates seedId as prefix with dynamic suffix length.
     */
    public static function generateUniquePublicationId(int $seedId): string
    {
        $prefix = 'PB'.min($seedId, 9999);
        $randomLength = max(4, 9 - strlen($prefix));
        $characters = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $charLength = strlen($characters);

        do {
            $suffix = '';
            for ($i = 0; $i < $randomLength; $i++) {
                $suffix .= $characters[random_int(0, $charLength - 1)];
            }
            $candidate = $prefix.$suffix;
        } while (static::where('publication_id', $candidate)->exists());

        return $candidate;
    }

    protected $casts = [
        'authors' => 'array',
        'information_confirmed' => 'boolean',
        'is_new_release' => 'boolean',
        'new_release_expires_at' => 'datetime',
        'is_boosted' => 'boolean',
        'boosted_at' => 'datetime',
        'boost_expires_at' => 'datetime',
        'boost_score' => 'integer',
        'impressions_count' => 'integer',
        'clicks_count' => 'integer',
        'views_count' => 'integer',
        'unique_views_count' => 'integer',
        'likes_count' => 'integer',
    ];

    protected $appends = [
        'attachment_url',
        'file_extension',
    ];

    protected function attachmentUrl(): Attribute
    {
        return Attribute::make(
            get: fn (): ?string => $this->attachment ? asset('storage/'.$this->attachment) : null,
        );
    }

    protected function fileExtension(): Attribute
    {
        return Attribute::make(
            get: function (): ?string {
                if (empty($this->attachment)) {
                    return null;
                }

                $path = parse_url((string) $this->attachment, PHP_URL_PATH) ?? (string) $this->attachment;
                $extension = pathinfo($path, PATHINFO_EXTENSION);

                return ! empty($extension) ? strtolower($extension) : null;
            },
        );
    }

    /**
     * Publications other members may see: the creator is not suspended or closed
     * and, for company publications, the page is visible too.
     */
    public function scopeVisibleToMembers(Builder $query): Builder
    {
        return $query
            ->where(fn (Builder $q) => $q
                ->whereNull($q->qualifyColumn('creator_id'))
                ->orWhereHas('creator', fn (Builder $creatorQuery) => $creatorQuery->visibleToMembers()))
            ->where(fn (Builder $q) => $q
                ->whereNull($q->qualifyColumn('industry_id'))
                ->orWhereHas('industry', fn (Builder $industryQuery) => $industryQuery->visibleToMembers()));
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    public function industry(): BelongsTo
    {
        return $this->belongsTo(Industry::class, 'industry_id');
    }

    public function views(): HasMany
    {
        return $this->hasMany(PublicationView::class, 'publication_id');
    }

    public function likes(): HasMany
    {
        return $this->hasMany(PublicationLike::class, 'publication_id');
    }

    public function adCampaigns(): MorphMany
    {
        return $this->morphMany(AdCampaign::class, 'boostable');
    }

    public function campaigns(): MorphMany
    {
        return $this->morphMany(AdCampaign::class, 'boostable');
    }

    public function activeCampaign(): MorphOne
    {
        return $this->morphOne(AdCampaign::class, 'boostable')
            ->where('status', AdCampaignStatus::ACTIVE)
            ->where('ends_at', '>', now());
    }

    public function latestCampaign(): MorphOne
    {
        return $this->morphOne(AdCampaign::class, 'boostable')
            ->latestOfMany();
    }

    public function getBoostStatus(): string
    {
        if ($this->isBoosted()) {
            return 'active';
        }

        $campaign = $this->relationLoaded('latestCampaign')
            ? $this->latestCampaign
            : ($this->relationLoaded('activeCampaign') && $this->activeCampaign ? $this->activeCampaign : $this->campaigns()->latest('id')->first());

        if (! $campaign) {
            return 'inactive';
        }

        $status = $campaign->status instanceof AdCampaignStatus
            ? $campaign->status->value
            : (string) $campaign->status;

        if ($status === 'paused') {
            return 'paused';
        }

        if ($status === 'active' && ($campaign->ends_at === null || $campaign->ends_at->isFuture())) {
            return 'active';
        }

        if ($status === 'completed' || ($campaign->ends_at && $campaign->ends_at->isPast())) {
            return 'completed';
        }

        if ($status === 'cancelled') {
            return 'cancelled';
        }

        if ($status === 'pending') {
            return 'pending';
        }

        return 'inactive';
    }

    public function isBoosted(): bool
    {
        return (bool) $this->is_boosted && ($this->boost_expires_at === null || $this->boost_expires_at->isFuture());
    }

    public function isBoostActive(): bool
    {
        return $this->isBoosted();
    }

    public function isNewRelease(): bool
    {
        if (! $this->is_new_release) {
            return false;
        }

        if ($this->new_release_expires_at === null) {
            return true;
        }

        $expiresAt = $this->new_release_expires_at instanceof CarbonInterface
            ? $this->new_release_expires_at
            : Carbon::parse($this->new_release_expires_at);

        return $expiresAt->isFuture();
    }

    public function getAdBadge(): ?string
    {
        if ($this->isBoosted()) {
            return 'Sponsored';
        }

        if ($this->isNewRelease()) {
            return 'New Release';
        }

        return null;
    }

    public function scopeBoosted(Builder $query): Builder
    {
        return $query->where('is_boosted', true)
            ->where('boost_expires_at', '>', now());
    }

    public function scopeNewRelease(Builder $query): Builder
    {
        return $query->where('is_new_release', true)
            ->where('new_release_expires_at', '>', now());
    }

    public function scopeFeedOrder(Builder $query): Builder
    {
        return $query->orderByDesc('is_boosted')
            ->orderByDesc('is_new_release')
            ->orderByDesc('boost_score')
            ->latest('id');
    }

    public function isLikedBy(?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        if ($this->relationLoaded('likes')) {
            return $this->likes->contains('user_id', $user->id);
        }

        return $this->likes()->where('user_id', $user->id)->exists();
    }

    public function getAdTitle(): string
    {
        return $this->title ?? 'Publication';
    }

    public function getAdDescription(): ?string
    {
        return $this->abstract ?? null;
    }

    public function getAdImageUrl(): ?string
    {
        return $this->attachment_url;
    }

    public function getAdDestinationUrl(): ?string
    {
        if (! empty($this->website_url)) {
            return $this->website_url;
        }

        if (! empty($this->attachment_url)) {
            return $this->attachment_url;
        }

        return url("/mu/publications/{$this->id}");
    }

    /**
     * Check whether the given user owns or represents this publication.
     */
    public function isOwnedBy(?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        if ((int) $user->id === (int) $this->creator_id) {
            return true;
        }

        if ($this->industry_id && $user->industry && (int) $user->industry->id === (int) $this->industry_id) {
            return true;
        }

        return $this->industry && (int) $this->industry->created_by === (int) $user->id;
    }

    /**
     * Record a publication view with unique reader deduplication and 30-second cooldown protection.
     */
    public function recordView(?User $user = null, ?string $ip = null): void
    {
        if (! in_array((string) $this->status, self::LIVE_STATUSES, true)) {
            return;
        }

        if ($this->isOwnedBy($user)) {
            return;
        }

        $viewCriteria = [
            'publication_id' => $this->id,
            'user_id' => $user?->id,
        ];

        if (! $user instanceof User) {
            $viewCriteria['ip_address'] = $ip;
        }

        $view = PublicationView::firstOrCreate(
            $viewCriteria,
            ['ip_address' => $ip]
        );

        if ($view->wasRecentlyCreated) {
            $this->increment('unique_views_count');
        }

        $userIdentifier = $user instanceof User ? 'user_'.$user->id : 'ip_'.($ip ?: 'unknown');
        $cooldownKey = "publication_view_throttle_{$this->id}_{$userIdentifier}";

        if (Cache::add($cooldownKey, true, now()->addSeconds(30))) {
            $this->increment('views_count');
        } elseif ($view->wasRecentlyCreated && (int) $this->views_count === 0) {
            $this->increment('views_count');
        }
    }
}
