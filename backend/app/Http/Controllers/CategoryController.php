<?php

namespace App\Http\Controllers;

use App\Http\Requests\CategoryNameRequest;
use App\Http\Resources\CategoryResource;
use App\Http\Responses\ApiErrorResponse;
use App\Models\Category;
use App\Models\User;
use App\Services\CategoryManagementService;
use App\Support\RoleAbilityMap;
use App\Support\RoleSetRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class CategoryController extends Controller
{
    public function index(
        Request $request,
        RoleAbilityMap $roleAbilityMap,
        RoleSetRules $roleSetRules,
    ): JsonResponse {
        $user = $request->user();
        $categories = Category::query();
        $effectiveRoles = $user instanceof User
            ? $roleSetRules->effectiveRoleNames($user->roles()->pluck('role_name')->all())
            : [];

        if ($user instanceof User && $effectiveRoles !== []) {
            Gate::authorize('viewAny', Category::class);
            $categories->visibleTo($user, $roleAbilityMap);
        } else {
            $categories->where('is_active', true);
        }

        $data = $categories->orderBy('id')->get()
            ->map(static fn (Category $category): array => (new CategoryResource($category, $effectiveRoles))->resolve($request))
            ->values()
            ->all();

        return response()->json(['data' => $data]);
    }

    public function show(
        Request $request,
        Category $category,
        RoleAbilityMap $roleAbilityMap,
        RoleSetRules $roleSetRules,
    ): CategoryResource|JsonResponse {
        $user = $request->user();
        $effectiveRoles = [];

        if ($user instanceof User) {
            $effectiveRoles = $roleSetRules->effectiveRoleNames(
                $user->roles()->pluck('role_name')->all(),
            );

            if ($effectiveRoles === []) {
                if (! $category->is_active) {
                    return $this->categoryNotFound();
                }
            } else {
                Gate::authorize('viewAny', Category::class);

                $isVisible = Category::query()
                    ->visibleTo($user, $roleAbilityMap)
                    ->whereKey($category->getKey())
                    ->exists();

                if (! $isVisible) {
                    return $this->categoryNotFound();
                }

                Gate::authorize('view', $category);
            }
        } elseif (! $category->is_active) {
            return $this->categoryNotFound();
        }

        return new CategoryResource($category, $effectiveRoles);
    }

    public function store(
        CategoryNameRequest $request,
        CategoryManagementService $categoryManagement,
    ): JsonResponse {
        $category = $categoryManagement->create($request->validated('name'));

        return (new CategoryResource($category))
            ->response()
            ->setStatusCode(201);
    }

    public function update(
        CategoryNameRequest $request,
        Category $category,
        CategoryManagementService $categoryManagement,
    ): JsonResponse {
        $category = $categoryManagement->update(
            $category,
            $request->validated('name'),
        );

        return (new CategoryResource($category))->response();
    }

    public function archive(
        Request $request,
        Category $category,
        CategoryManagementService $categoryManagement,
    ): JsonResponse {
        $this->rejectUnknownRequestFields($request, []);

        return (new CategoryResource($categoryManagement->archive($category)))
            ->response();
    }

    public function reactivate(
        Request $request,
        Category $category,
        CategoryManagementService $categoryManagement,
    ): JsonResponse {
        $this->rejectUnknownRequestFields($request, []);

        return (new CategoryResource($categoryManagement->reactivate($category)))
            ->response();
    }

    private function categoryNotFound(): JsonResponse
    {
        return ApiErrorResponse::make(
            'NOT_FOUND',
            'The requested category was not found.',
            404,
        );
    }
}
