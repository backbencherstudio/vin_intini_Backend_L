<?php

namespace App\Http\Controllers\Api;

use App\Enums\IndustryJobPostStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\PublicationResource;
use App\Models\Industry;
use App\Models\IndustryCategory;
use App\Models\IndustryJobApplication;
use App\Models\IndustryJobPost;
use App\Models\IndustryJobPostLike;
use App\Models\IndustryJobPostSave;
use App\Models\IndustryProduct;
use App\Models\IndustryProductLike;
use App\Models\IndustrySections;
use App\Models\Publication;
use App\Models\PublicationLike;
use App\Services\Industry\SharedIndustryNetworks;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Str;

class IndustryProfileController extends Controller
{
    /**
     * Get cursor-paginated job posts of a specific industry profile.
     */
    public function jobs(Request $request, string|int $identifier): JsonResponse
    {
        $industry = $this->findIndustry($identifier);

        if (! $industry instanceof Industry) {
            return response()->json([
                'success' => false,
                'message' => 'Industry not found.',
            ], 404);
        }

        $today = Carbon::today()->toDateString();

        $query = IndustryJobPost::query()
            ->where('industry_id', $industry->id)
            ->where('status', IndustryJobPostStatus::PUBLISHED)
            ->where(function ($q) use ($today): void {
                $q->whereNull('announcement_start_date')
                    ->orWhere('announcement_start_date', '<=', $today);
            })
            ->where(function ($q) use ($today): void {
                $q->whereNull('announcement_end_date')
                    ->orWhere('announcement_end_date', '>=', $today);
            });

        // Optional search and filters
        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(function ($q) use ($search, $like): void {
                $q->where('job_title', 'LIKE', $like)
                    ->orWhere('job_id', $search)
                    ->orWhere('position', 'LIKE', $like);
            });
        }

        // Older posts spell these freely ("Full-time", "Full-Time", "full_time"), so both
        // sides are compared in one form (see jobChoiceKey).
        if ($request->filled('work_mode')) {
            $query->whereRaw(self::JOB_CHOICE_SQL_WORK_MODE.' = ?', [self::jobChoiceKey((string) $request->input('work_mode'))]);
        }

        if ($request->filled('employment_type')) {
            $query->whereRaw(self::JOB_CHOICE_SQL_EMPLOYMENT.' = ?', [self::jobChoiceKey((string) $request->input('employment_type'))]);
        }

        if ($request->filled('network_type')) {
            $query->where('network_type', $request->input('network_type'));
        }

        $perPage = min(max($request->integer('per_page', $request->integer('limit', 10)), 1), 100);
        $totalJobs = (clone $query)->count();

        // The live posts before the filters above, for the filter choices.
        $filterBase = IndustryJobPost::query()
            ->where('industry_id', $industry->id)
            ->where('status', IndustryJobPostStatus::PUBLISHED)
            ->where(fn ($q) => $q->whereNull('announcement_start_date')->orWhere('announcement_start_date', '<=', $today))
            ->where(fn ($q) => $q->whereNull('announcement_end_date')->orWhere('announcement_end_date', '>=', $today));

        // Numbered pages (company Jobs tab) when `page` is sent; otherwise the cursor list as before.
        $numbered = $request->filled('page') && ! $request->filled('cursor');
        $query->with([
            'state:id,name',
            'city:id,name',
        ])
            ->withCount('applications')
            ->latest('id');
        $paginated = $numbered
            ? $query->paginate(perPage: $perPage, page: max($request->integer('page'), 1), total: $totalJobs)
            : $query->cursorPaginate(perPage: $perPage, cursor: $request->input('cursor'));

        $currentUser = auth('api')->user() ?? auth()->user();

        $jobIds = $paginated->pluck('id')->all();
        $likedJobIds = [];
        $savedJobIds = [];
        $appliedJobs = [];

        if ($currentUser && ! empty($jobIds)) {
            $likedJobIds = IndustryJobPostLike::where('user_id', $currentUser->id)
                ->whereIn('industry_job_post_id', $jobIds)
                ->pluck('industry_job_post_id', 'industry_job_post_id')
                ->all();

            $savedJobIds = IndustryJobPostSave::where('user_id', $currentUser->id)
                ->whereIn('industry_job_post_id', $jobIds)
                ->pluck('industry_job_post_id', 'industry_job_post_id')
                ->all();

            $appliedJobs = IndustryJobApplication::where('applicant_id', $currentUser->id)
                ->whereIn('job_id', $jobIds)
                ->pluck('status', 'job_id')
                ->all();
        }

        $isOwnIndustry = $currentUser && (int) $industry->created_by === (int) $currentUser->id;
        $industryInfo = [
            'id' => $industry->id,
            'name' => $industry->name,
            'slug' => $industry->slug,
            'logo' => $industry->logo,
            'has_verified_badge' => (bool) $industry?->has_verified_badge,
            'is_own_industry' => $isOwnIndustry,
        ];

        $data = $paginated->getCollection()->map(function ($job) use ($likedJobIds, $savedJobIds, $appliedJobs, $industryInfo): array {
            $isApplied = isset($appliedJobs[$job->id]);
            $applicationStatus = null;
            if ($isApplied) {
                $rawStatus = $appliedJobs[$job->id];
                $applicationStatus = $rawStatus instanceof \BackedEnum ? $rawStatus->value : (string) $rawStatus;
            }

            return [
                'id' => $job->id,
                'job_id' => $job->job_id,
                'slug' => $job->slug,
                'job_title' => $job->job_title,
                'work_mode' => $job->work_mode,
                'employment_type' => $job->employment_type,
                'network_type' => $job->network_type,
                'state' => $job->state ? [
                    'id' => $job->state->id,
                    'name' => $job->state->name,
                ] : null,
                'city' => $job->city ? [
                    'id' => $job->city->id,
                    'name' => $job->city->name,
                ] : null,
                'salary_min' => $job->salary_min !== null ? (string) $job->salary_min : null,
                'salary_max' => $job->salary_max !== null ? (string) $job->salary_max : null,
                'salary_type' => $job->salary_type,
                'applications_count' => (int) ($job->applications_count ?? 0),
                'views_count' => (int) ($job->views_count ?? 0),
                'job_description' => Str::limit(strip_tags((string) $job->job_description), 150),
                'is_liked' => isset($likedJobIds[$job->id]),
                'is_saved' => isset($savedJobIds[$job->id]),
                'is_applied' => $isApplied,
                'application_status' => $applicationStatus,
                'industry' => $industryInfo,
            ];
        });

        return response()->json([
            'success' => true,
            'message' => 'Industry job posts retrieved successfully.',
            'industry' => $industryInfo,
            'data' => $data,
            'total' => $totalJobs,
            'pagination' => $numbered
                ? [
                    'per_page' => $paginated->perPage(),
                    'current_page' => $paginated->currentPage(),
                    'last_page' => $paginated->lastPage(),
                    'from' => $paginated->firstItem(),
                    'to' => $paginated->lastItem(),
                    'has_more_pages' => $paginated->hasMorePages(),
                    'total' => $totalJobs,
                ]
                : [
                    'per_page' => $paginated->perPage(),
                    'next_cursor' => $paginated->nextCursor()?->encode(),
                    'prev_cursor' => $paginated->previousCursor()?->encode(),
                    'has_more_pages' => $paginated->hasMorePages(),
                ],
            'filters' => $this->jobFilters($filterBase),
        ]);
    }

    /** SQL giving a job's work mode / employment type in the form jobChoiceKey() makes. */
    private const JOB_CHOICE_SQL_WORK_MODE = "LOWER(REPLACE(REPLACE(TRIM(work_mode), '-', '_'), ' ', '_'))";

    private const JOB_CHOICE_SQL_EMPLOYMENT = "LOWER(REPLACE(REPLACE(TRIM(employment_type), '-', '_'), ' ', '_'))";

    /** "Full-Time", "full time" and "full_time" all become "full_time". */
    private static function jobChoiceKey(string $value): string
    {
        return strtolower(str_replace(['-', ' '], '_', trim($value)));
    }

    /** "full_time" -> "Full-time", "on_site" -> "On-site". */
    private static function jobChoiceLabel(string $key): string
    {
        return ucfirst(str_replace('_', '-', $key));
    }

    /**
     * Filter choices for a company's Jobs tab: the networks, job types and workplaces its
     * live posts actually have, each spelling variant shown once.
     *
     * @return array{networks: list<string>, employment_types: list<array{value: string, label: string}>, work_modes: list<array{value: string, label: string}>}
     */
    private function jobFilters(Builder $live): array
    {
        $used = $live->select(['network_type', 'employment_type', 'work_mode'])->distinct()->get();

        $choices = fn (string $column) => $used->pluck($column)
            ->filter(fn ($value): bool => is_string($value) && trim($value) !== '')
            ->map(fn (string $value): string => self::jobChoiceKey($value))
            ->unique()
            ->sort()
            ->map(fn (string $key): array => ['value' => $key, 'label' => self::jobChoiceLabel($key)])
            ->values()
            ->all();

        return [
            'networks' => $used->pluck('network_type')->filter()->unique()->sort()->values()->all(),
            'employment_types' => $choices('employment_type'),
            'work_modes' => $choices('work_mode'),
        ];
    }

    /**
     * Get cursor-paginated products/advertisements of a specific industry profile.
     */
    public function products(Request $request, string|int $identifier): JsonResponse
    {
        $industry = $this->findIndustry($identifier);

        if (! $industry instanceof Industry) {
            return response()->json([
                'success' => false,
                'message' => 'Industry not found.',
            ], 404);
        }

        $currentUser = auth('api')->user() ?? auth()->user();

        // Auto-expire products whose boost or new release has expired
        IndustryProduct::where('industry_id', $industry->id)
            ->where('is_boosted', true)
            ->whereNotNull('boost_expires_at')
            ->where('boost_expires_at', '<=', now())
            ->update(['is_new_release' => false, 'is_boosted' => false]);

        IndustryProduct::where('industry_id', $industry->id)
            ->where('is_new_release', true)
            ->whereNotNull('new_release_expires_at')
            ->where('new_release_expires_at', '<=', now())
            ->update(['is_new_release' => false]);

        $query = IndustryProduct::query()
            ->where('industry_id', $industry->id)
            ->where('status', 'active')
            ->with(['activeCampaign']);

        // Optional search and filters (optimized by product_name and product_id)
        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $sanitized = addcslashes($search, '%_');
            $query->where(function ($q) use ($search, $sanitized): void {
                $q->where('product_id', $search)
                    ->orWhere('product_id', 'LIKE', "{$sanitized}%")
                    ->orWhere('product_name', 'LIKE', "%{$sanitized}%");
            });
        }

        if ($request->filled('section_id')) {
            $query->where('section_id', $request->integer('section_id'));
        }

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->integer('category_id'));
        }

        if ($request->filled('network_type')) {
            SharedIndustryNetworks::whereProductInNetwork($query, (string) $request->input('network_type'));
        }

        if ($request->filled('industry_type')) {
            $query->where('industry_type', $request->input('industry_type'));
        }

        $perPage = min(max($request->integer('per_page', $request->integer('limit', 12)), 1), 100);
        $totalProducts = (clone $query)->count();

        // Boosted products appear first; non-boosted new products follow in newest-first order.
        // Numbered pages (company Products tab) when `page` is sent; otherwise the cursor list as before.
        $numbered = $request->filled('page') && ! $request->filled('cursor');
        $query->orderByDesc('is_boosted')->orderByDesc('id');
        $paginated = $numbered
            ? $query->paginate(perPage: $perPage, page: max($request->integer('page'), 1), total: $totalProducts)
            : $query->cursorPaginate(perPage: $perPage, cursor: $request->input('cursor'));

        // Batch load liked status for current user
        $productIds = $paginated->pluck('id')->all();
        $likedProductIds = [];
        if ($currentUser && ! empty($productIds)) {
            $likedProductIds = IndustryProductLike::where('user_id', $currentUser->id)
                ->whereIn('industry_product_id', $productIds)
                ->pluck('industry_product_id', 'industry_product_id')
                ->all();
        }

        $isOwnIndustry = $currentUser && (int) $industry->created_by === (int) $currentUser->id;
        $industryInfo = [
            'id' => $industry->id,
            'name' => $industry->name,
            'slug' => $industry->slug,
            'logo' => $industry->logo,
            'has_verified_badge' => (bool) $industry?->has_verified_badge,
            'is_own_industry' => $isOwnIndustry,
        ];

        $data = $paginated->getCollection()->map(function ($product) use ($likedProductIds, $industryInfo): array {
            $imageUrl = null;
            if ($product->image) {
                $imageUrl = str_starts_with($product->image, 'http')
                    ? $product->image
                    : asset('storage/'.ltrim($product->image, '/'));
            }

            $isBoosted = (bool) $product->isBoosted();
            $isNewRelease = (bool) $product->isNewRelease();
            $adCampaignId = $isBoosted ? ($product->relationLoaded('activeCampaign') ? $product->activeCampaign?->id : $product->activeCampaign()->value('id')) : null;
            $badge = $product->getAdBadge();

            return [
                'id' => $product->id,
                'product_id' => $product->product_id,
                'product_name' => $product->product_name,
                'slug' => $product->slug,
                'views_count' => (int) ($product->views_count ?? 0),
                'likes_count' => (int) ($product->likes_count ?? 0),
                'is_liked' => isset($likedProductIds[$product->id]),
                'image_url' => $imageUrl,
                'network_type' => $product->network_type,
                'industry_type' => $product->industry_type,
                'description' => Str::limit(strip_tags((string) $product->description), 150),
                'is_boosted' => $isBoosted,
                'badge' => $badge,
                'ad_campaign_id' => $adCampaignId,
                'is_new_release' => $isNewRelease,
                'industry' => $industryInfo,
            ];
        });

        return response()->json([
            'success' => true,
            'message' => 'Industry products retrieved successfully.',
            'industry' => $industryInfo,
            'data' => $data,
            'total' => $totalProducts,
            'pagination' => $numbered
                ? [
                    'per_page' => $paginated->perPage(),
                    'current_page' => $paginated->currentPage(),
                    'last_page' => $paginated->lastPage(),
                    'from' => $paginated->firstItem(),
                    'to' => $paginated->lastItem(),
                    'has_more_pages' => $paginated->hasMorePages(),
                    'total' => $totalProducts,
                ]
                : [
                    'per_page' => $paginated->perPage(),
                    'next_cursor' => $paginated->nextCursor()?->encode(),
                    'prev_cursor' => $paginated->previousCursor()?->encode(),
                    'has_more_pages' => $paginated->hasMorePages(),
                ],
            'filters' => $this->productFilters($industry),
        ]);
    }

    /** Industries whose sections list products; "publications" sections hold publications. */
    private const PRODUCT_INDUSTRIES = ['biotechnology', 'psychotropics'];

    /**
     * Filter choices for a company's Products tab: only the product sections and categories
     * that hold at least one of its active products. A section of a shared industry (see
     * config/industry.php) belongs to both networks.
     *
     * @return array{sections: list<array<string, mixed>>, categories: list<array<string, mixed>>}
     */
    private function productFilters(Industry $industry): array
    {
        $used = IndustryProduct::query()
            ->where('industry_id', $industry->id)
            ->where('status', 'active')
            ->whereNotNull('section_id')
            ->select(['section_id', 'category_id'])
            ->distinct()
            ->get();

        $sections = IndustrySections::query()
            ->whereIn('id', $used->pluck('section_id')->unique()->all())
            ->whereIn('industry_type', self::PRODUCT_INDUSTRIES)
            ->orderBy('network_type')
            ->ordered()
            ->get(['id', 'name', 'network_type', 'industry_type'])
            ->map(fn (IndustrySections $section): array => [
                'id' => $section->id,
                'name' => $section->name,
                'industry_type' => $section->industry_type,
                'networks' => SharedIndustryNetworks::isShared($section->industry_type)
                    ? ['psychology', 'neuroscience']
                    : [$section->network_type],
            ])
            ->values()
            ->all();

        $categories = IndustryCategory::query()
            ->whereIn('id', $used->pluck('category_id')->filter()->unique()->all())
            ->whereIn('section_id', array_column($sections, 'id'))
            ->ordered()
            ->get(['id', 'category_name', 'section_id'])
            ->map(fn (IndustryCategory $category): array => [
                'id' => $category->id,
                'name' => $category->category_name,
                'section_id' => $category->section_id,
            ])
            ->values()
            ->all();

        return ['sections' => $sections, 'categories' => $categories];
    }

    /**
     * Get cursor-paginated publications of a specific industry profile.
     */
    public function publications(Request $request, string|int $identifier): JsonResponse
    {
        $industry = $this->findIndustry($identifier);

        if (! $industry instanceof Industry) {
            return response()->json([
                'success' => false,
                'message' => 'Industry not found.',
            ], 404);
        }

        $currentUser = auth('api')->user() ?? auth()->user();

        $query = Publication::query()
            ->where('industry_id', $industry->id)
            ->whereIn('status', Publication::LIVE_STATUSES);

        // Search the title, ID, abstract and author names (authors is a JSON list,
        // compared as text; utf8mb4 so accented names match too).
        if ($request->filled('search')) {
            $like = '%'.addcslashes(trim((string) $request->input('search')), '%_\\').'%';
            $query->where(function ($q) use ($like): void {
                $q->where('title', 'LIKE', $like)
                    ->orWhere('publication_id', 'LIKE', $like)
                    ->orWhere('abstract', 'LIKE', $like)
                    ->orWhereRaw('CAST(authors AS CHAR CHARACTER SET utf8mb4) LIKE ?', [$like]);
            });
        }

        if ($request->filled('publication_type')) {
            $query->where('publication_type', $request->input('publication_type'));
        }

        if ($request->filled('network_type')) {
            $query->where('network_type', $request->input('network_type'));
        }

        // Status among the live ones; "published" also covers the older "active".
        if ($request->filled('status')) {
            $status = (string) $request->input('status');
            $query->whereIn('status', $status === Publication::STATUS_PUBLISHED
                ? [Publication::STATUS_PUBLISHED, Publication::STATUS_ACTIVE]
                : [$status]);
        }

        $perPage = min(max($request->integer('per_page', $request->integer('limit', 12)), 1), 100);
        $totalPublications = (clone $query)->count();

        // Numbered pages (company Publications tab) when `page` is sent; otherwise the cursor list.
        $numbered = $request->filled('page') && ! $request->filled('cursor');
        $query->with([
            'creator:id,first_name,last_name,username,profile_image',
            'industry:id,created_by,name,slug,logo,website,created_by',
        ])->latest('id');
        $paginated = $numbered
            ? $query->paginate(perPage: $perPage, page: max($request->integer('page'), 1), total: $totalPublications)
            : $query->cursorPaginate(perPage: $perPage, cursor: $request->input('cursor'));

        // Batch load liked status for current user
        $pubIds = $paginated->pluck('id')->all();
        $likedIds = [];
        if ($currentUser && ! empty($pubIds)) {
            $likedIds = PublicationLike::whereIn('publication_id', $pubIds)
                ->where('user_id', $currentUser->id)
                ->pluck('publication_id', 'publication_id')
                ->all();
        }

        $data = $paginated->getCollection()->map(fn ($pub) => (new PublicationResource($pub, $likedIds))->resolve());

        return response()->json([
            'success' => true,
            'message' => 'Industry publications retrieved successfully.',
            'industry' => [
                'id' => $industry->id,
                'name' => $industry->name,
                'slug' => $industry->slug,
            ],
            'data' => $data,
            'total' => $totalPublications,
            'pagination' => $numbered
                ? [
                    'per_page' => $paginated->perPage(),
                    'current_page' => $paginated->currentPage(),
                    'last_page' => $paginated->lastPage(),
                    'from' => $paginated->firstItem(),
                    'to' => $paginated->lastItem(),
                    'has_more_pages' => $paginated->hasMorePages(),
                    'total' => $totalPublications,
                ]
                : [
                    'per_page' => $paginated->perPage(),
                    'next_cursor' => $paginated->nextCursor()?->encode(),
                    'prev_cursor' => $paginated->previousCursor()?->encode(),
                    'has_more_pages' => $paginated->hasMorePages(),
                ],
            'filters' => $this->publicationFilters($industry),
        ]);
    }

    /**
     * Filter choices for a company's Publications tab: the networks, categories and
     * statuses its live publications actually have ("active" is shown as published).
     *
     * @return array{networks: list<string>, types: list<array{value: string, label: string}>, statuses: list<string>}
     */
    private function publicationFilters(Industry $industry): array
    {
        $used = Publication::query()
            ->where('industry_id', $industry->id)
            ->whereIn('status', Publication::LIVE_STATUSES)
            ->select(['network_type', 'publication_type', 'status'])
            ->distinct()
            ->get();

        $statuses = $used->pluck('status')
            ->map(fn ($status): string => $status === Publication::STATUS_ACTIVE ? Publication::STATUS_PUBLISHED : (string) $status)
            ->unique();

        return [
            'networks' => $used->pluck('network_type')->filter()->unique()->sort()->values()->all(),
            'types' => $used->pluck('publication_type')->filter()->unique()->sort()
                ->map(fn (string $type): array => ['value' => $type, 'label' => Publication::publicationTypeLabel($type)])
                ->values()->all(),
            // In the order the statuses are listed on the model.
            'statuses' => array_values(array_intersect(Publication::LIVE_STATUSES, $statuses->all())),
        ];
    }

    /**
     * Get cursor-paginated related industries for the visited industry profile,
     * matching the visited industry's industry category, ordered randomly,
     * and excluding any industries the current user already follows.
     */
    public function relatedIndustries(Request $request, string|int $identifier): JsonResponse
    {
        $industry = $this->findIndustry($identifier);

        if (! $industry instanceof Industry) {
            return response()->json([
                'success' => false,
                'message' => 'Industry not found.',
            ], 404);
        }

        $currentUser = auth('api')->user() ?? auth()->user();

        $query = Industry::query()
            ->visibleToMembers()
            ->where('id', '!=', $industry->id);

        if (! empty($industry->industry)) {
            $query->where('industry', $industry->industry);
        }

        if ($currentUser) {
            $query->whereDoesntHave('follows', function ($q) use ($currentUser): void {
                $q->where('user_id', $currentUser->id);
            });
        }

        // Optional search by name or tagline
        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search): void {
                $q->where('name', 'LIKE', "%{$search}%")
                    ->orWhere('tagline', 'LIKE', "%{$search}%");
            });
        }

        $cursor = null;
        if ($request->filled('cursor')) {
            try {
                $cursor = Cursor::fromEncoded($request->input('cursor'));
            } catch (\Throwable) {
                $cursor = null;
            }
        }

        $seed = $cursor ? (int) ($cursor->parameter('seed') ?? 0) : 0;
        if ($seed <= 0) {
            $seed = $request->integer('seed', 0);
            if ($seed <= 0) {
                $seed = random_int(100000, 999999);
            }
        }

        $offset = $cursor ? (int) ($cursor->parameter('offset') ?? 0) : 0;
        $offset = max(0, $offset);
        $perPage = min(max($request->integer('per_page', $request->integer('limit', 10)), 1), 100);

        $allIds = (clone $query)->pluck('id')->all();
        $total = count($allIds);

        // Deterministic pseudo-random sorting based on seed
        usort($allIds, fn ($a, $b): int => strcmp(md5($seed.'_'.$a), md5($seed.'_'.$b)));

        $slice = array_slice($allIds, $offset, $perPage);
        $hasMorePages = ($offset + count($slice)) < $total;

        $nextCursor = $hasMorePages
            ? (new Cursor(['offset' => $offset + count($slice), 'seed' => $seed]))->encode()
            : null;

        $prevCursor = $offset > 0
            ? (new Cursor(['offset' => max(0, $offset - $perPage), 'seed' => $seed]))->encode()
            : null;

        $industries = $slice !== []
            ? Industry::whereIn('id', $slice)
                ->withCount('followers')
                ->get()
                ->keyBy('id')
            : collect();

        $data = collect($slice)
            ->map(fn ($id) => $industries->get($id))
            ->filter()
            ->values()
            ->map(fn (Industry $ind): array => [
                'id' => $ind->id,
                'name' => $ind->name,
                'slug' => $ind->slug,
                'industry' => $ind->industry,
                'tagline' => $ind->tagline,
                'address' => $ind->address,
                'website' => $ind->website,
                'company_size' => $ind->company_size,
                'logo' => $ind->logo,
                'has_verified_badge' => (bool) $ind?->has_verified_badge,
                'cover_image' => $ind->cover_image,
                'followers_count' => (int) ($ind->followers_count ?? 0),
                'is_following' => false,
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Related industries retrieved successfully.',
            'industry' => [
                'id' => $industry->id,
                'name' => $industry->name,
                'slug' => $industry->slug,
                'industry' => $industry->industry,
            ],
            'data' => $data,
            'total' => $total,
            'pagination' => [
                'per_page' => $perPage,
                'next_cursor' => $nextCursor,
                'prev_cursor' => $prevCursor,
                'has_more_pages' => $hasMorePages,
            ],
        ]);
    }

    /**
     * Resolve industry model by ID or slug. Pages of suspended or closed owners
     * are hidden from other members; admins and the owner still see them.
     */
    private function findIndustry(string|int $identifier): ?Industry
    {
        $industry = is_numeric($identifier)
            ? Industry::find((int) $identifier)
            : Industry::where('slug', $identifier)->first();

        if (! $industry instanceof Industry) {
            return null;
        }

        $viewer = auth('api')->user() ?? auth()->user();

        if ($viewer !== null && ($viewer->hasRole('admin') || (int) $industry->created_by === (int) $viewer->id)) {
            return $industry;
        }

        return $industry->isVisibleToMembers() ? $industry : null;
    }
}
