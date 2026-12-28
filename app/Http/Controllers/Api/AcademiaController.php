<?php

namespace App\Http\Controllers\Api;

use App\Enums\IndustryJobPostStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\PostBaccalaureateCategoryResource;
use App\Http\Resources\PostBaccalaureateProgramResource;
use App\Http\Resources\StateResource;
use App\Models\AcademiaPostBaccalaureateCategory;
use App\Models\State;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AcademiaController extends Controller
{
    public function getStates(Request $request): JsonResponse
    {
        $today = Carbon::today()->toDateString();

        $states = State::withCount([
            'universities',
            'residencies',
            'facilities',
            'postBaccalaureatePrograms',
            'industryJobPosts as jobs_count' => function ($query) use ($today): void {
                $query->where('status', IndustryJobPostStatus::PUBLISHED)
                    ->where(function ($q) use ($today): void {
                        $q->whereNull('announcement_start_date')
                            ->orWhere('announcement_start_date', '<=', $today);
                    })
                    ->where(function ($q) use ($today): void {
                        $q->whereNull('announcement_end_date')
                            ->orWhere('announcement_end_date', '>=', $today);
                    });
            },
        ])
            ->when($request->filled('search'), function ($query) use ($request): void {
                $search = $request->input('search');
                $query->where(function ($q) use ($search): void {
                    $q->where('name', 'LIKE', "%{$search}%")
                        ->orWhere('code', 'LIKE', "%{$search}%");
                });
            })
            ->orderBy('name')
            ->get();

        return response()->json([
            'success' => true,
            'data' => StateResource::collection($states),
        ]);
    }

    public function getStateDetails($code): JsonResponse
    {
        $today = Carbon::today()->toDateString();

        $state = State::where('code', $code)
            ->with(['universities', 'residencies', 'facilities', 'postBaccalaureatePrograms.categories'])
            ->withCount([
                'universities',
                'residencies',
                'facilities',
                'postBaccalaureatePrograms',
                'industryJobPosts as jobs_count' => function ($query) use ($today): void {
                    $query->where('status', IndustryJobPostStatus::PUBLISHED)
                        ->where(function ($q) use ($today): void {
                            $q->whereNull('announcement_start_date')
                                ->orWhere('announcement_start_date', '<=', $today);
                        })
                        ->where(function ($q) use ($today): void {
                            $q->whereNull('announcement_end_date')
                                ->orWhere('announcement_end_date', '>=', $today);
                        });
                },
            ])
            ->firstOrFail();

        return response()->json([
            'success' => true,
            'data' => new StateResource($state),
        ]);
    }

    public function getUniversities(Request $request, $code): JsonResponse
    {
        $degreeFilter = $request->query('degree', 'All');
        $search = trim((string) $request->query('search', ''));

        $sortOrder = strtolower($request->query('sort', 'asc')) === 'desc' ? 'desc' : 'asc';

        $perPage = $request->integer('limit', $request->integer('per_page', 15));
        $perPage = max(1, min($perPage, 100));

        $state = State::where('code', $code)->first();

        if (! $state) {
            return response()->json(['status' => 'error', 'message' => 'State not found'], 404);
        }

        $query = $state->universities();

        if ($search !== '') {
            $query->where('academia_universities.name', 'like', '%'.$search.'%');
        }

        if ($degreeFilter !== 'All' && ! empty($degreeFilter)) {
            $query->where(function ($q) use ($degreeFilter): void {
                $q->whereJsonContains('psychology_degrees', $degreeFilter)
                    ->orWhereJsonContains('counseling_degrees', $degreeFilter)
                    ->orWhereJsonContains('neuroscience_degrees', $degreeFilter);
            });
        }

        // alphabetical order
        $query->orderBy('academia_universities.name', $sortOrder);

        $paginator = $query->paginate($perPage);

        $paginator->getCollection()->transform(function ($university) use ($state) {
            $university->state_name = $state->name;
            $university->state_code = $state->code;

            return $university;
        });

        return response()->json([
            'success' => true,
            'message' => 'Universities retrieved successfully.',
            'data' => $paginator->items(),
            'total' => $paginator->total(),
            'limit' => $paginator->perPage(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'total_page' => $paginator->lastPage(),
            'filters' => [
                'applied_degree' => $degreeFilter,
                'search' => $search ?: null,
                'sort' => $sortOrder,
            ],
        ], 200);
    }

    public function getResidencies(Request $request, $code): JsonResponse
    {
        // One degree (?degree=MD) or several (?degree=MD,DO or ?degree[]=MD&degree[]=DO): a program
        // matches when it has any of them.
        $degreeFilters = $this->residencyDegreeFilters($request->query('degree'));
        $degreeFilter = $degreeFilters === [] ? 'All' : implode(',', $degreeFilters);
        $search = trim((string) $request->query('search', ''));
        $perPage = $request->integer('limit', $request->integer('per_page', 15));
        $perPage = max(1, min($perPage, 100));
        $sortOrder = strtolower($request->query('sort', 'asc')) === 'desc' ? 'desc' : 'asc';

        $state = State::where('code', $code)->first();

        if (! $state) {
            return response()->json([
                'status' => 'error',
                'message' => 'State not found',
            ], 404);
        }

        $query = $state->residencies();

        if ($search !== '') {
            $query->where('academia_medical_residencies.program_name', 'like', '%'.$search.'%');
        }

        if ($degreeFilters !== []) {
            $query->where(function ($q) use ($degreeFilters): void {
                foreach ($degreeFilters as $degree) {
                    if (in_array(strtolower($degree), ['residency', 'residencies', 'md-do'], true)) {
                        $q->orWhereJsonContains('degree_types', 'Residency')
                            ->orWhereJsonContains('degree_types', 'Residencies')
                            ->orWhereJsonContains('degree_types', 'MD-DO');
                    } else {
                        $q->orWhereJsonContains('degree_types', $degree);
                    }
                }
            });
        }

        // alphabetical order
        $query->orderBy('academia_medical_residencies.program_name', $sortOrder);

        $paginator = $query->paginate($perPage);

        $paginator->getCollection()->transform(function ($residency) use ($state) {
            $residency->state_name = $state->name;
            $residency->state_code = $state->code;

            if (is_array($residency->degree_types)) {
                $residency->degree_types = array_values(array_unique(array_map(
                    static fn ($deg) => is_string($deg) && in_array(strtolower(trim($deg)), ['md-do', 'residencies'], true)
                        ? 'Residency'
                        : $deg,
                    $residency->degree_types
                )));
            }

            return $residency;
        });

        return response()->json([
            'success' => true,
            'message' => 'Residencies retrieved successfully.',
            'status' => 'success',
            // 'state_name' => $state->name,
            'data' => $paginator->items(),
            'stats' => [
                'total_residencies' => $paginator->total(),
            ],
            'total' => $paginator->total(),
            'limit' => $paginator->perPage(),
            'current_page' => $paginator->currentPage(),
            'total_page' => $paginator->lastPage(),
            'last_page' => $paginator->lastPage(),
            'filters' => [
                'applied_degree' => $degreeFilter,
                'search' => $search !== '' ? $search : null,
                'sort' => $sortOrder,
            ],
        ], 200);
    }

    public function getFacilities(Request $request, $code): JsonResponse
    {
        $type = $request->query('type');
        $search = trim((string) $request->query('search', ''));
        $perPage = $request->integer('limit', $request->integer('per_page', 15));
        $perPage = max(1, min($perPage, 100));
        $sortOrder = strtolower($request->query('sort', 'asc')) === 'desc' ? 'desc' : 'asc';

        $state = State::where('code', $code)->first();

        if (! $state) {
            return response()->json([
                'status' => 'error',
                'message' => 'State not found',
            ], 404);
        }

        $query = $state->facilities();

        $query->when($type, fn ($q) => $q->where('type', $type));

        $query->when($search !== '', fn ($q) => $q->where('academia_facilities.name', 'like', '%'.$search.'%'));

        // alphabetical order
        $query->orderBy('academia_facilities.name', $sortOrder);

        $paginator = $query->paginate($perPage);

        $paginator->getCollection()->transform(function ($facility) use ($state) {
            $facility->state_name = $state->name;
            $facility->state_code = $state->code;

            return $facility;
        });

        return response()->json([
            'success' => true,
            'message' => 'Facilities retrieved successfully.',
            'status' => 'success',
            // 'state_name' => $state->name,
            'data' => $paginator->items(),
            'stats' => [
                'total_facilities' => $paginator->total(),
            ],
            'total' => $paginator->total(),
            'limit' => $paginator->perPage(),
            'current_page' => $paginator->currentPage(),
            'total_page' => $paginator->lastPage(),
            'last_page' => $paginator->lastPage(),
            'filters' => [
                'type' => $type ?: null,
                'search' => $search !== '' ? $search : null,
                'sort' => $sortOrder,
            ],
        ], 200);
    }

    public function getJobs(Request $request, $code): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));
        $perPage = $request->integer('limit', $request->integer('per_page', 15));
        $perPage = max(1, min($perPage, 100));
        $sortOrder = strtolower($request->query('sort', 'asc')) === 'desc' ? 'desc' : 'asc';

        $state = State::where('code', $code)->first();

        if (! $state) {
            return response()->json([
                'status' => 'error',
                'message' => 'State not found',
            ], 404);
        }

        $baseQuery = $state->jobs();
        if ($search !== '') {
            $baseQuery->where(function ($q) use ($search): void {
                $q->where('title', 'like', "%$search%")
                    ->orWhere('company_name', 'like', "%$search%");
            });
        }

        $stateTotalCount = (clone $baseQuery)->where('category', 'state_institution')->count();
        $privateTotalCount = (clone $baseQuery)->where('category', 'private_practice')->count();

        $statePaginator = (clone $baseQuery)->where('category', 'state_institution')
            ->orderBy('title', $sortOrder)
            ->paginate($perPage, ['*'], 'page');

        $privatePaginator = (clone $baseQuery)->where('category', 'private_practice')
            ->orderBy('title', $sortOrder)
            ->paginate($perPage, ['*'], 'page');

        $lastPage = max($statePaginator->lastPage(), $privatePaginator->lastPage());

        return response()->json([
            'success' => true,
            'message' => 'Jobs retrieved successfully.',
            'status' => 'success',
            'data' => [
                'state_institution' => [
                    'total_offerings' => $stateTotalCount,
                    'items' => $statePaginator->items(),
                ],
                'private_practice' => [
                    'total_offerings' => $privateTotalCount,
                    'items' => $privatePaginator->items(),
                ],
            ],
            'total' => $stateTotalCount + $privateTotalCount,
            'limit' => $perPage,
            'current_page' => $statePaginator->currentPage(),
            'total_page' => $lastPage,
            'last_page' => $lastPage,
            'filters' => [
                'search' => $search !== '' ? $search : null,
                'sort' => $sortOrder,
            ],
        ], 200);
    }

    public function getCities(Request $request, string $code): JsonResponse
    {
        $state = State::where('code', $code)->first();

        if (! $state) {
            return response()->json([
                'status' => 'error',
                'message' => 'State not found',
            ], 404);
        }

        $cities = $state->cities()
            ->when($request->filled('search'), function ($query) use ($request): void {
                $query->where('name', 'LIKE', '%'.$request->input('search').'%');
            })
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()->json([
            'success' => true,
            'message' => 'Cities retrieved successfully.',
            'data' => $cities,
            'total' => $cities->count(),
            'state' => [
                'id' => $state->id,
                'name' => $state->name,
                'code' => $state->code,
            ],
        ], 200);
    }

    public function getPostBaccalaureatePrograms(Request $request, string $code): JsonResponse
    {
        $categoryFilter = trim((string) $request->query('category', $request->query('degree', 'All')));
        $search = trim((string) $request->query('search', ''));
        $perPage = max(1, min($request->integer('limit', $request->integer('per_page', 15)), 100));
        $sortOrder = strtolower((string) $request->query('sort', 'asc')) === 'desc' ? 'desc' : 'asc';

        $state = State::where('code', $code)->first();

        if (! $state) {
            return response()->json([
                'status' => 'error',
                'message' => 'State not found',
            ], 404);
        }

        $query = $state->postBaccalaureatePrograms()
            ->with(['state', 'categories']);

        if ($search !== '') {
            $query->where(function ($q) use ($search): void {
                $q->where('academia_post_baccalaureate_programs.program_name', 'like', '%'.$search.'%')
                    ->orWhere('academia_post_baccalaureate_programs.program_details', 'like', '%'.$search.'%')
                    ->orWhere('academia_post_baccalaureate_programs.location', 'like', '%'.$search.'%')
                    ->orWhereHas('categories', function ($catQuery) use ($search): void {
                        $catQuery->where('academia_post_baccalaureate_categories.name', 'like', '%'.$search.'%');
                    });
            });
        }

        // Several categories at once (?categories[]=3&categories[]=7 or ?categories=3,7): a program
        // matches when it has any of them.
        $categoryIds = $this->postBaccalaureateCategoryIds($request->query('categories'));

        if ($categoryIds !== []) {
            $query->whereHas('categories', function ($catQuery) use ($categoryIds): void {
                $catQuery->whereIn('academia_post_baccalaureate_categories.id', $categoryIds);
            });
        } elseif ($categoryFilter !== '' && strcasecmp($categoryFilter, 'All') !== 0) {
            $query->whereHas('categories', function ($catQuery) use ($categoryFilter): void {
                if (ctype_digit($categoryFilter)) {
                    $catQuery->where('academia_post_baccalaureate_categories.id', (int) $categoryFilter);
                } else {
                    $catQuery->where('academia_post_baccalaureate_categories.name', $categoryFilter);
                }
            });
        }

        $query->orderBy('academia_post_baccalaureate_programs.program_name', $sortOrder)
            ->orderBy('academia_post_baccalaureate_programs.id', $sortOrder);

        $paginator = $query->paginate($perPage);

        $categories = AcademiaPostBaccalaureateCategory::query()
            ->active()
            ->ordered()
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Post-baccalaureate programs retrieved successfully.',
            'status' => 'success',
            'data' => PostBaccalaureateProgramResource::collection($paginator->items())->resolve($request),
            'categories' => PostBaccalaureateCategoryResource::collection($categories)->resolve($request),
            'stats' => [
                'total_programs' => $paginator->total(),
            ],
            'total' => $paginator->total(),
            'limit' => $paginator->perPage(),
            'current_page' => $paginator->currentPage(),
            'total_page' => $paginator->lastPage(),
            'last_page' => $paginator->lastPage(),
            'filters' => [
                'applied_category' => $categoryFilter,
                'applied_categories' => $categoryIds,
                'search' => $search !== '' ? $search : null,
                'sort' => $sortOrder,
            ],
        ], 200);
    }

    /**
     * @return list<int>
     */
    private function postBaccalaureateCategoryIds(mixed $value): array
    {
        $values = is_array($value) ? $value : explode(',', (string) $value);

        $ids = array_map(
            fn ($id): int => (int) trim((string) $id),
            array_filter($values, fn ($id): bool => is_scalar($id) && ctype_digit(trim((string) $id)) && (int) $id > 0)
        );

        // There are only a handful of categories; the cap keeps odd requests cheap.
        return array_slice(array_values(array_unique($ids)), 0, 50);
    }

    /**
     * The degree filter of the residencies list; "All" or nothing means no filter.
     *
     * @return list<string>
     */
    private function residencyDegreeFilters(mixed $value): array
    {
        $values = is_array($value) ? $value : explode(',', (string) $value);

        $degrees = array_filter(
            array_map(fn ($degree): string => is_scalar($degree) ? trim((string) $degree) : '', $values),
            fn (string $degree): bool => $degree !== '' && strcasecmp($degree, 'All') !== 0 && mb_strlen($degree) <= 50
        );

        // There are only a few degree types; the cap keeps odd requests cheap.
        return array_slice(array_values(array_unique($degrees)), 0, 10);
    }

    public function getPostBaccalaureateCategories(Request $request): JsonResponse
    {
        $categories = AcademiaPostBaccalaureateCategory::query()
            ->active()
            ->ordered()
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Post-baccalaureate categories retrieved successfully.',
            'data' => PostBaccalaureateCategoryResource::collection($categories)->resolve($request),
        ], 200);
    }
}
