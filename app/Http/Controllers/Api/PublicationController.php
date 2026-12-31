<?php

namespace App\Http\Controllers\Api;

use App\Enums\PlanType;
use App\Http\Controllers\Controller;
use App\Http\Requests\StorePublicationRequest;
use App\Http\Requests\UpdatePublicationRequest;
use App\Http\Resources\PublicationResource;
use App\Models\Publication;
use App\Models\PublicationLike;
use App\Models\PublicationView;
use App\Models\User;
use App\Services\Advertising\BoostSettingService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PublicationController extends Controller
{
    /**
     * Public Publications Feed.
     * Supports filtering by network_type, tab (professional vs peer_reviewed),
     * publication_type, keyword search, and pagination.
     */
    public function feed(Request $request): JsonResponse
    {
        if ($request->filled('network_type')) {
            $rawNet = strtolower(str_replace(['_', '-'], '', (string) $request->input('network_type')));
            if (str_contains($rawNet, 'neuro')) {
                $request->merge(['network_type' => 'neuroscience']);
            } elseif (str_contains($rawNet, 'psych')) {
                $request->merge(['network_type' => 'psychology']);
            }
        }

        if ($request->filled('publication_type')) {
            $request->merge([
                'publication_type' => Publication::normalizePublicationTypeInput((string) $request->input('publication_type')),
            ]);
        }

        if ($request->has('publication_focus')) {
            $request->merge([
                'publication_focus' => Publication::encodeFocusStorage($request->input('publication_focus')),
            ]);
        }

        $request->validate([
            'network_type' => ['required', 'string', 'in:psychology,neuroscience'],
            'publication_type' => ['nullable', 'string', 'in:'.implode(',', Publication::ALLOWED_PUBLICATION_TYPES)],
            'publication_focus' => ['nullable', 'string', 'max:2000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'cursor' => ['nullable', 'string'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        // Auto-expire publications whose boost or new release expired
        Publication::where('is_boosted', true)
            ->whereNotNull('boost_expires_at')
            ->where('boost_expires_at', '<=', now())
            ->update(['is_boosted' => false]);

        Publication::where('is_new_release', true)
            ->whereNotNull('new_release_expires_at')
            ->where('new_release_expires_at', '<=', now())
            ->update(['is_new_release' => false]);

        $query = Publication::query()
            ->visibleToMembers()
            ->whereIn('status', Publication::LIVE_STATUSES)
            ->where('network_type', $request->input('network_type'))
            ->with(['creator', 'industry', 'activeCampaign'])
            ->feedOrder();

        // Filter by Publication Category
        if ($request->filled('publication_type')) {
            $query->where('publication_type', $request->input('publication_type'));
        }

        // Optional filter by Publication Focus (supports single or multiple focuses)
        if ($request->filled('publication_focus')) {
            $focuses = Publication::normalizeFocusList($request->input('publication_focus'));
            if ($focuses !== []) {
                $query->whereMatchesAnyFocus($focuses);
            }
        }

        $perPage = min(max($request->integer('per_page', 12), 1), 100);
        // Numbered pages (web Publications page) when `page` is sent;
        // otherwise the cursor "load more" list as before (mobile app).
        $numbered = $request->filled('page') && ! $request->filled('cursor');
        $paginated = $numbered
            ? $query->paginate(perPage: $perPage, page: $request->integer('page'))
            : $query->cursorPaginate(perPage: $perPage, cursor: $request->input('cursor'));

        // Batch load likes for authenticated user to prevent N+1
        $likedIds = [];
        if (auth('api')->check()) {
            $pubIds = $paginated->pluck('id')->all();
            $likedIds = PublicationLike::whereIn('publication_id', $pubIds)
                ->where('user_id', auth('api')->id())
                ->pluck('publication_id', 'publication_id')
                ->all();
        }

        return response()->json([
            'success' => true,
            'message' => 'Publications retrieved successfully.',
            'data' => PublicationResource::collection($paginated->items())->map(fn ($res) => (new PublicationResource($res->resource, $likedIds))->resolve()),
            'pagination' => $numbered
                ? [
                    'per_page' => $paginated->perPage(),
                    'current_page' => $paginated->currentPage(),
                    'last_page' => $paginated->lastPage(),
                    'from' => $paginated->firstItem(),
                    'to' => $paginated->lastItem(),
                    'has_more_pages' => $paginated->hasMorePages(),
                    'total' => $paginated->total(),
                ]
                : [
                    'per_page' => $paginated->perPage(),
                    'next_cursor' => $paginated->nextCursor()?->encode(),
                    'prev_cursor' => $paginated->previousCursor()?->encode(),
                    'has_more_pages' => $paginated->hasMorePages(),
                ],
        ]);
    }

    /**
     * Personalized Homepage Publications Feed matched against the user's Brain Health Fields of Interest.
     */
    public function recommended(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = auth('api')->user();
        $userInterests = [];
        if ($user) {
            $rawInterests = $user->profile?->interests;
            if (is_array($rawInterests)) {
                $userInterests = array_values(array_filter(array_map(
                    fn ($item): string => trim((string) $item),
                    $rawInterests
                )));
            }
        }

        if ($request->filled('network_type')) {
            $rawNet = strtolower(str_replace(['_', '-'], '', (string) $request->input('network_type')));
            if (str_contains($rawNet, 'neuro')) {
                $request->merge(['network_type' => 'neuroscience']);
            } elseif (str_contains($rawNet, 'psych')) {
                $request->merge(['network_type' => 'psychology']);
            }
        }

        if ($request->filled('publication_type')) {
            $request->merge([
                'publication_type' => Publication::normalizePublicationTypeInput((string) $request->input('publication_type')),
            ]);
        }

        $request->validate([
            'focus' => ['nullable', 'string', 'max:150'],
            'network_type' => ['nullable', 'string', 'in:psychology,neuroscience'],
            'publication_type' => ['nullable', 'string', 'in:'.implode(',', Publication::ALLOWED_PUBLICATION_TYPES)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            'cursor' => ['nullable', 'string'],
        ]);

        $requestedFocus = trim((string) $request->input('focus', ''));
        $targetFocuses = $requestedFocus !== '' ? [$requestedFocus] : $userInterests;
        $lowerFocuses = array_values(array_unique(array_map(strtolower(...), $targetFocuses)));

        $perPage = min(max($request->integer('per_page', 10), 1), 50);

        $baseQuery = Publication::query()
            ->visibleToMembers()
            ->whereIn('status', Publication::LIVE_STATUSES)
            ->with(['creator', 'industry', 'activeCampaign'])
            ->feedOrder();

        if ($request->filled('network_type')) {
            $baseQuery->where('network_type', $request->input('network_type'));
        }

        if ($request->filled('publication_type')) {
            $baseQuery->where('publication_type', $request->input('publication_type'));
        }

        $isFallback = false;
        if ($lowerFocuses !== []) {
            $matchedQuery = (clone $baseQuery)->whereMatchesAnyFocus($targetFocuses);
            $matchedCount = (clone $matchedQuery)->count();

            if ($matchedCount > 0 || $requestedFocus !== '') {
                $paginated = $matchedQuery->cursorPaginate(perPage: $perPage, cursor: $request->input('cursor'));
            } elseif ($request->boolean('include_fallback', true)) {
                $isFallback = true;
                $paginated = $baseQuery->cursorPaginate(perPage: $perPage, cursor: $request->input('cursor'));
            } else {
                $paginated = $matchedQuery->cursorPaginate(perPage: $perPage, cursor: $request->input('cursor'));
            }
        } elseif ($request->boolean('include_fallback', true)) {
            $isFallback = true;
            $paginated = $baseQuery->cursorPaginate(perPage: $perPage, cursor: $request->input('cursor'));
        } else {
            return response()->json([
                'success' => true,
                'message' => 'No brain health interests configured yet.',
                'user_interests' => [],
                'is_fallback' => false,
                'data' => [],
                'pagination' => [
                    'per_page' => $perPage,
                    'next_cursor' => null,
                    'prev_cursor' => null,
                    'has_more_pages' => false,
                ],
            ]);
        }

        $likedIds = [];
        if ($user) {
            $pubIds = collect($paginated->items())->pluck('id')->all();
            if ($pubIds !== []) {
                $likedIds = PublicationLike::whereIn('publication_id', $pubIds)
                    ->where('user_id', $user->id)
                    ->pluck('publication_id', 'publication_id')
                    ->all();
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Recommended publications retrieved successfully.',
            'user_interests' => $userInterests,
            'active_focus' => $requestedFocus !== '' ? $requestedFocus : null,
            'is_fallback' => $isFallback,
            'data' => PublicationResource::collection($paginated->items())->map(fn ($res) => (new PublicationResource($res->resource, $likedIds))->resolve()),
            'pagination' => [
                'per_page' => $paginated->perPage(),
                'next_cursor' => $paginated->nextCursor()?->encode(),
                'prev_cursor' => $paginated->previousCursor()?->encode(),
                'has_more_pages' => $paginated->hasMorePages(),
            ],
        ]);
    }

    /**
     * Show single publication details and record unique view.
     */
    public function show(Request $request, int|string $id): JsonResponse
    {
        $publication = $this->findPublication($id, ['creator', 'industry', 'activeCampaign']);

        $user = auth('api')->user();
        $isAdmin = $user && method_exists($user, 'hasRole') && ($user->hasRole('admin') || $user->hasRole('super-admin'));
        $isLive = in_array((string) $publication->status, Publication::LIVE_STATUSES, true);
        // Publications of suspended or closed members (or their pages) are hidden from others.
        $isOwnerVisible = Publication::query()->whereKey($publication->id)->visibleToMembers()->exists();

        if ((! $isLive || ! $isOwnerVisible) && ! $publication->isOwnedBy($user) && ! $isAdmin) {
            return response()->json([
                'success' => false,
                'message' => 'Publication not found.',
            ], 404);
        }

        if ($isLive) {
            $publication->recordView($user, $request->ip());
        }

        return response()->json([
            'success' => true,
            'message' => 'Publication details retrieved successfully.',
            'data' => (new PublicationResource($publication->fresh(['creator', 'industry', 'activeCampaign'])))->resolve(),
        ]);
    }

    /**
     * Toggle like on publication.
     */
    public function toggleLike(Request $request, int|string $id): JsonResponse
    {
        $user = auth('api')->user();
        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized.',
            ], 401);
        }

        $publication = $this->findPublication($id);

        return DB::transaction(function () use ($publication, $user, $request) {
            $like = PublicationLike::where('publication_id', $publication->id)
                ->where('user_id', $user->id)
                ->first();

            if ($like) {
                $like->delete();
                $publication->decrement('likes_count');
                $isLiked = false;
                $message = 'Publication unliked successfully.';
            } else {
                PublicationLike::create([
                    'publication_id' => $publication->id,
                    'user_id' => $user->id,
                ]);
                $publication->increment('likes_count');
                $isLiked = true;
                $message = 'Publication liked successfully.';

                // Automatically count view if user has not yet viewed and publication is live
                if (in_array((string) $publication->status, Publication::LIVE_STATUSES, true)) {
                    $publication->recordView($user, $request->ip());
                }
            }

            $freshPub = $publication->fresh();

            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => [
                    'publication_id' => $publication->id,
                    'is_liked' => $isLiked,
                    'likes_count' => (int) $freshPub->likes_count,
                    'views_count' => (int) $freshPub->views_count,
                    'unique_views_count' => (int) ($freshPub->unique_views_count ?? 0),
                ],
            ]);
        });
    }

    /**
     * Create a new publication.
     */
    public function store(StorePublicationRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = auth('api')->user();
        $validated = $request->validated();

        $hasIndustryPlan = $user->hasActiveSubscription(PlanType::INDUSTRY);

        // Determine ownership and publication type
        if ($hasIndustryPlan && $user->industry) {
            $industryId = $user->industry->id;
            $publicationType = $validated['publication_type'] ?? Publication::TYPE_PROFESSIONAL;
        } else {
            // Premium individual researcher
            $industryId = null;
            $publicationType = $validated['publication_type'];
        }

        // Handle attachment upload (PDF/Document)
        $attachmentPath = null;
        if ($request->hasFile('attachment')) {
            $attachmentPath = $request->file('attachment')->store('publications/attachments', 'public');
        }

        // Format authors array
        $authors = $this->formatAuthors($request->input('authors'));

        // Generate clean unique slug
        $baseSlug = Str::slug($validated['title']);
        $uniqueSlug = $baseSlug.'-'.Str::lower(Str::random(6));

        $status = $validated['status'] ?? Publication::STATUS_PUBLISHED;
        $newReleaseHours = app(BoostSettingService::class)->getNewReleaseHours();
        $isNewRelease = in_array($status, Publication::LIVE_STATUSES, true) && $newReleaseHours > 0;
        $newReleaseExpiresAt = $isNewRelease ? now()->addHours($newReleaseHours) : null;

        $publication = Publication::create([
            'creator_id' => $user->id,
            'industry_id' => $industryId,
            'network_type' => $validated['network_type'],
            'publication_type' => $publicationType,
            'publication_focus' => $validated['publication_focus'] ?? null,
            'title' => $validated['title'],
            'slug' => $uniqueSlug,
            'authors' => $authors,
            'abstract' => $validated['abstract'],
            'website_url' => $validated['website_url'] ?? null,
            'attachment' => $attachmentPath,
            'information_confirmed' => (bool) $request->boolean('information_confirmed', true),
            'status' => $status,
            'is_new_release' => $isNewRelease,
            'new_release_expires_at' => $newReleaseExpiresAt,
            'views_count' => 0,
            'unique_views_count' => 0,
            'likes_count' => 0,
        ]);

        $publication->load(['creator', 'industry']);

        return response()->json([
            'success' => true,
            'message' => 'Publication submitted successfully.',
            'data' => (new PublicationResource($publication))->resolve(),
        ], 201);
    }

    /**
     * My Listings: List publications owned by the current user or their industry.
     */
    public function myListings(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = auth('api')->user();
        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $query = Publication::query()->with(['creator', 'industry', 'activeCampaign'])->latest('id');

        // If user belongs to an Industry, load industry publications. Also after the plan ends:
        // the owner can then still see and delete them, just not edit them.
        if ($user->industry) {
            // Their own personal publications too, such as one an admin handed over to them.
            $industryId = $user->industry->id;
            $query->where(fn ($owned) => $owned
                ->where('industry_id', $industryId)
                ->orWhere(fn ($personal) => $personal->where('creator_id', $user->id)->whereNull('industry_id')));
        } else {
            // Individual user publications
            $query->where('creator_id', $user->id)->whereNull('industry_id');
        }

        if ($request->filled('status')) {
            $requestedStatus = Publication::normalizeStatusInput((string) $request->input('status'));
            if ($requestedStatus === Publication::STATUS_PUBLISHED) {
                $query->whereIn('status', [Publication::STATUS_PUBLISHED, Publication::STATUS_ACTIVE]);
            } elseif ($requestedStatus !== null) {
                $query->where('status', $requestedStatus);
            }
        }

        if ($request->filled('network_type')) {
            $network = strtolower(trim((string) $request->input('network_type')));
            if (in_array($network, ['psychology', 'neuroscience'], true)) {
                $query->where('network_type', $network);
            }
        }

        if ($request->filled('search')) {
            $search = $request->input('search');
            $query->where(function ($q) use ($search): void {
                $q->where('title', 'LIKE', "%{$search}%")
                    ->orWhere('publication_id', 'LIKE', "%{$search}%")
                    ->orWhere('abstract', 'LIKE', "%{$search}%");
            });
        }

        $perPage = min(max($request->integer('per_page', 10), 1), 100);
        $paginated = $query->paginate($perPage);

        $cards = $this->calculatePublicationCards($user);

        return response()->json([
            'success' => true,
            'message' => 'My publications retrieved successfully.',
            'cards' => $cards,
            'data' => PublicationResource::collection($paginated->items())->map(fn ($r) => (new PublicationResource($r->resource))->resolve()),
            'pagination' => [
                'current_page' => $paginated->currentPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'last_page' => $paginated->lastPage(),
                'has_more_pages' => $paginated->hasMorePages(),
            ],
        ]);
    }

    /**
     * Get single publication data for editing.
     */
    public function editData(Request $request, int|string $id): JsonResponse
    {
        $user = auth('api')->user();
        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $publication = $this->findPublication($id, ['creator', 'industry']);

        if (! $this->authorizePublicationAction($user, $publication)) {
            return response()->json([
                'success' => false,
                'message' => 'You do not have permission to view or edit this publication.',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => (new PublicationResource($publication))->resolve(),
        ]);
    }

    /**
     * Update an existing publication.
     */
    public function update(UpdatePublicationRequest $request, int|string $id): JsonResponse
    {
        $user = auth('api')->user();
        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $publication = $this->findPublication($id);

        if (! $this->authorizePublicationAction($user, $publication)) {
            return response()->json([
                'success' => false,
                'message' => 'You do not have permission to update this publication.',
            ], 403);
        }

        if (($planError = $this->planEndedResponse($user)) instanceof JsonResponse) {
            return $planError;
        }

        $validated = $request->validated();

        // Handle replacement of attachment file
        if ($request->hasFile('attachment')) {
            if ($publication->attachment && Storage::disk('public')->exists($publication->attachment)) {
                Storage::disk('public')->delete($publication->attachment);
            }
            $publication->attachment = $request->file('attachment')->store('publications/attachments', 'public');
        }

        // Re-generate slug if title changed
        if (isset($validated['title']) && $validated['title'] !== $publication->title) {
            $baseSlug = Str::slug($validated['title']);
            $publication->slug = $baseSlug.'-'.Str::lower(Str::random(6));
            $publication->title = $validated['title'];
        }

        if (array_key_exists('authors', $validated)) {
            $publication->authors = $this->formatAuthors($validated['authors']);
        }

        foreach (['network_type', 'abstract', 'status'] as $field) {
            if (isset($validated[$field])) {
                $publication->{$field} = $validated[$field];
            }
        }

        if (array_key_exists('website_url', $validated)) {
            $publication->website_url = $validated['website_url'];
        }

        if (array_key_exists('publication_focus', $validated)) {
            $publication->publication_focus = $validated['publication_focus'];
        }

        if (isset($validated['publication_type'])) {
            $publication->publication_type = $validated['publication_type'];
        }

        $publication->save();
        $publication->load(['creator', 'industry']);

        return response()->json([
            'success' => true,
            'message' => 'Publication updated successfully.',
            'data' => (new PublicationResource($publication))->resolve(),
        ]);
    }

    /**
     * Quick status update.
     */
    public function updateStatus(Request $request, int|string $id): JsonResponse
    {
        $user = auth('api')->user();
        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        if ($request->filled('status')) {
            $request->merge([
                'status' => Publication::normalizeStatusInput((string) $request->input('status')),
            ]);
        }

        $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', Publication::ALLOWED_STATUSES)],
        ]);

        $publication = $this->findPublication($id);

        if (! $this->authorizePublicationAction($user, $publication)) {
            return response()->json([
                'success' => false,
                'message' => 'You do not have permission to update this publication status.',
            ], 403);
        }

        // Taking a publication down is always allowed; putting it (back) live needs a plan.
        if (in_array($request->input('status'), Publication::LIVE_STATUSES, true)
            && ($planError = $this->planEndedResponse($user)) instanceof JsonResponse) {
            return $planError;
        }

        $publication->status = $request->input('status');
        $publication->save();

        return response()->json([
            'success' => true,
            'message' => 'Publication status updated successfully.',
            'data' => [
                'id' => $publication->id,
                'status' => $publication->status,
            ],
        ]);
    }

    /**
     * Soft delete a publication.
     */
    public function destroy(Request $request, int|string $id): JsonResponse
    {
        $user = auth('api')->user();
        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.'], 401);
        }

        $publication = $this->findPublication($id);

        if (! $this->authorizePublicationAction($user, $publication)) {
            return response()->json([
                'success' => false,
                'message' => 'You do not have permission to delete this publication.',
            ], 403);
        }

        $publication->delete();

        return response()->json([
            'success' => true,
            'message' => 'Publication removed successfully.',
        ]);
    }

    /**
     * Find publication by id, publication_id, or slug.
     */
    private function findPublication(int|string $id, array $relations = []): Publication
    {
        $raw = trim((string) $id);
        $query = Publication::query()
            ->where(function ($q) use ($raw): void {
                $q->where('publication_id', $raw)
                    ->orWhere('slug', $raw);
                if (ctype_digit($raw)) {
                    $q->orWhere('id', (int) $raw);
                }
            });

        if ($relations !== []) {
            $query->with($relations);
        }

        return $query->firstOrFail();
    }

    /**
     * Authorize user action on publication:
     * 1. System admin can perform any action.
     * 2. Creator can perform action if matching.
     * 3. For company publications, member of the industry can perform action.
     */
    /**
     * After a Premium or Industry Pro plan ends, existing publications stay on the site and can be
     * deleted (or taken down), but not edited or re-published until the member subscribes again.
     */
    private function planEndedResponse(User $user): ?JsonResponse
    {
        if ($user->hasRole('admin') || $user->hasRole('super-admin') || $user->hasActiveSubscription()) {
            return null;
        }

        return response()->json([
            'success' => false,
            'code' => 'plan_required',
            'message' => 'Your plan has ended. Your publications stay on Mind Unite, and you can still delete them, but editing or re-publishing them needs a Premium or Industry Pro plan.',
        ], 403);
    }

    private function authorizePublicationAction(User $user, Publication $publication): bool
    {
        if (method_exists($user, 'hasRole') && ($user->hasRole('admin') || $user->hasRole('super-admin'))) {
            return true;
        }

        if ($publication->creator_id && $publication->creator_id === $user->id) {
            return true;
        }

        return $publication->industry_id && $user->industry && $user->industry->id === $publication->industry_id;
    }

    /**
     * Format authors array or string.
     */
    private function formatAuthors(mixed $authors): ?array
    {
        if (empty($authors)) {
            return null;
        }

        if (is_string($authors)) {
            $decoded = json_decode($authors, true);
            if (is_array($decoded)) {
                $authors = $decoded;
            } else {
                $authors = explode(',', $authors);
            }
        }

        if (is_array($authors)) {
            return array_values(array_filter(array_map(trim(...), $authors)));
        }

        return null;
    }

    /**
     * Calculate summary metric cards for the current user's or company's publications.
     *
     * @return array<string, mixed>
     */
    private function calculatePublicationCards(User $user): array
    {
        $now = Carbon::now();
        $startOfCurrentMonth = $now->copy()->startOfMonth();
        $endOfCurrentMonth = $now->copy()->endOfMonth();
        $startOfLastMonth = $startOfCurrentMonth->copy()->subMonthNoOverflow();
        $endOfLastMonth = $startOfLastMonth->copy()->endOfMonth();

        $publicationScope = Publication::query();
        if ($user->industry) {
            $industryId = $user->industry->id;
            $publicationScope->where(fn ($owned) => $owned
                ->where('industry_id', $industryId)
                ->orWhere(fn ($personal) => $personal->where('creator_id', $user->id)->whereNull('industry_id')));
        } else {
            $publicationScope->where('creator_id', $user->id)->whereNull('industry_id');
        }

        $publicationIds = (clone $publicationScope)->select('id');

        // 1. Total Publications
        $totalPublications = (clone $publicationScope)->count();
        $lastMonthPublications = (clone $publicationScope)
            ->where('created_at', '<=', $endOfLastMonth)
            ->count();
        $publicationsGrowth = $this->calculatePercentageChange($totalPublications, $lastMonthPublications);

        // 2. Active / Live Publications (published, complete, seeking_peer_review, legacy active)
        $activePublications = (clone $publicationScope)
            ->whereIn('status', Publication::LIVE_STATUSES)
            ->count();
        $lastMonthActive = (clone $publicationScope)
            ->whereIn('status', Publication::LIVE_STATUSES)
            ->where('created_at', '<=', $endOfLastMonth)
            ->count();
        $activeGrowth = $this->calculatePercentageChange($activePublications, $lastMonthActive);

        // 3. Publications Views (Total + Unique)
        $storedViewsCount = (int) (clone $publicationScope)->sum('views_count');
        $logViewsCount = PublicationView::whereIn('publication_id', $publicationIds)->count();
        $totalViews = max($storedViewsCount, $logViewsCount);
        $totalUniqueViews = max(
            (int) (clone $publicationScope)->sum('unique_views_count'),
            $logViewsCount
        );

        $currentMonthViews = PublicationView::whereIn('publication_id', $publicationIds)
            ->whereBetween('created_at', [$startOfCurrentMonth, $endOfCurrentMonth])
            ->count();
        $lastMonthViews = PublicationView::whereIn('publication_id', $publicationIds)
            ->whereBetween('created_at', [$startOfLastMonth, $endOfLastMonth])
            ->count();
        $viewsGrowth = $this->calculatePercentageChange($currentMonthViews, $lastMonthViews);

        // 4. Total Likes
        $storedLikesCount = (int) (clone $publicationScope)->sum('likes_count');
        $logLikesCount = PublicationLike::whereIn('publication_id', $publicationIds)->count();
        $totalLikes = max($storedLikesCount, $logLikesCount);

        $currentMonthLikes = PublicationLike::whereIn('publication_id', $publicationIds)
            ->whereBetween('created_at', [$startOfCurrentMonth, $endOfCurrentMonth])
            ->count();
        $lastMonthLikes = PublicationLike::whereIn('publication_id', $publicationIds)
            ->whereBetween('created_at', [$startOfLastMonth, $endOfLastMonth])
            ->count();
        $likesGrowth = $this->calculatePercentageChange($currentMonthLikes, $lastMonthLikes);

        $allPubCard = [
            'title' => 'All Publications',
            'total' => (int) $totalPublications,
            'growth' => sprintf('%s%s%%', $publicationsGrowth >= 0 ? '+' : '-', abs($publicationsGrowth)),
            'growth_text' => sprintf('%s%s%% from last month', $publicationsGrowth >= 0 ? '+' : '-', abs($publicationsGrowth)),
            'growth_percentage' => abs($publicationsGrowth),
            'is_positive' => $publicationsGrowth >= 0,
        ];

        $activePubCard = [
            'title' => 'Active Publication',
            'total' => (int) $activePublications,
            'growth' => sprintf('%s%s%%', $activeGrowth >= 0 ? '+' : '-', abs($activeGrowth)),
            'growth_text' => sprintf('%s%s%% from last month', $activeGrowth >= 0 ? '+' : '-', abs($activeGrowth)),
            'growth_percentage' => abs($activeGrowth),
            'badge' => $activeGrowth === 0.0 ? 'Scale' : sprintf('%s%s%%', $activeGrowth >= 0 ? '+' : '-', abs($activeGrowth)),
            'is_positive' => $activeGrowth >= 0,
        ];

        $viewsCard = [
            'title' => 'Publication Views',
            'total' => (int) $totalViews,
            'unique_total' => (int) $totalUniqueViews,
            'growth' => sprintf('%s%s%%', $viewsGrowth >= 0 ? '+' : '-', abs($viewsGrowth)),
            'growth_text' => sprintf('%s%s%% from last month', $viewsGrowth >= 0 ? '+' : '-', abs($viewsGrowth)),
            'growth_percentage' => abs($viewsGrowth),
            'is_positive' => $viewsGrowth >= 0,
        ];

        $likesCard = [
            'title' => 'Total Likes',
            'total' => (int) $totalLikes,
            'growth' => sprintf('%s%s%%', $likesGrowth >= 0 ? '+' : '-', abs($likesGrowth)),
            'growth_text' => sprintf('%s%s%% from last month', $likesGrowth >= 0 ? '+' : '-', abs($likesGrowth)),
            'growth_percentage' => abs($likesGrowth),
            'is_positive' => $likesGrowth >= 0,
        ];

        $totalImpressions = (int) (clone $publicationScope)->sum('impressions_count');
        $totalClicks = (int) (clone $publicationScope)->sum('clicks_count');
        $boostedCount = (clone $publicationScope)->where('is_boosted', true)->count();

        $impressionsCard = [
            'title' => 'Boost Impressions',
            'total' => (int) $totalImpressions,
            'growth' => sprintf('%d Boosted', $boostedCount),
            'growth_text' => sprintf('%d active boosted', $boostedCount),
            'growth_percentage' => 0,
            'badge' => sprintf('%d Boosted', $boostedCount),
            'is_positive' => true,
        ];

        return [
            'all_publications' => $allPubCard,
            'total_publications' => $allPubCard,
            'active_publications' => $activePubCard,
            'publication_views' => $viewsCard,
            'publications_views' => $viewsCard,
            'total_likes' => $likesCard,
            'boost_impressions' => $impressionsCard,
            'total_impressions' => $impressionsCard,
            'total_clicks' => $totalClicks,
        ];
    }

    private function calculatePercentageChange(float $current, float $previous): float
    {
        if ($previous === 0.0) {
            return $current > 0 ? 100.0 : 0.0;
        }

        return round((($current - $previous) / $previous) * 100, 1);
    }
}
