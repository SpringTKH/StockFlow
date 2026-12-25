<?php

namespace App\Http\Controllers;

use App\Exceptions\ProductPriceConflictException;
use App\Exceptions\ProductReactivationConflictException;
use App\Exceptions\ProductSkuConflictException;
use App\Http\Requests\ProductPriceRequest;
use App\Http\Requests\ProductRequest;
use App\Http\Requests\ProductUpdateRequest;
use App\Http\Requests\UploadProductImageRequest;
use App\Http\Resources\ProductPriceResource;
use App\Http\Resources\ProductResource;
use App\Http\Responses\ApiErrorResponse;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\User;
use App\Services\InventoryAvailabilityReader;
use App\Services\ProductImageService;
use App\Support\RoleAbilityMap;
use App\Support\RoleSetRules;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ProductController extends Controller
{
    public function prices(
        Request $request,
        string $productId,
        RoleAbilityMap $roleAbilityMap,
        RoleSetRules $roleSetRules,
    ): array|JsonResponse {
        $product = Product::query()
            ->with('prices')
            ->whereStrictId($productId)
            ->first();

        if (! $product) {
            return $this->productNotFound();
        }

        $user = $request->user();
        if (! $user instanceof User) {
            return ['data' => []];
        }

        $supportedPrices = $product->prices->whereIn(
            'currency_code',
            array_values(config('country_currency', [])),
        );

        $effectiveRoles = $roleSetRules->effectiveRoleNames(
            $user->roles()->pluck('role_name')->all(),
        );

        if ($effectiveRoles === []) {
            return ['data' => []];
        }

        if (in_array('Customer', $effectiveRoles, true)) {
            $currency = config("country_currency.{$user->account_country}");
            if (! is_string($currency)
                || ! $product->is_active
                || ! $product->category()->where('is_active', true)->exists()) {
                return ['data' => []];
            }

            $price = $supportedPrices
                ->first(fn (ProductPrice $record) => $record->currency_code === $currency);

            return [
                'data' => $price
                    ? [ProductPriceResource::fieldsFor($price, false)]
                    : [],
            ];
        }

        if (array_intersect($effectiveRoles, ['Admin', 'Manager', 'Staff', 'Viewer']) === []) {
            throw new AuthorizationException;
        }

        if (! $roleAbilityMap->allows($effectiveRoles, 'products.view')) {
            throw new AuthorizationException;
        }

        $canViewCost = $roleAbilityMap->allows($effectiveRoles, 'products.view_cost_price');

        return [
            'data' => $supportedPrices
                ->sortBy('currency_code')
                ->values()
                ->map(fn (ProductPrice $price) => ProductPriceResource::fieldsFor($price, $canViewCost))
                ->all(),
        ];
    }

    public function putPrice(
        ProductPriceRequest $request,
        Product $product,
        string $currency,
    ): JsonResponse {
        Gate::authorize('managePrices', $product);

        if (! preg_match('/\A(?:MYR|SGD|USD)\z/D', $currency)
            || ! DB::table('currencies')->where('currency_code', $currency)->exists()) {
            throw ValidationException::withMessages([
                'currency' => 'The selected currency is not supported.',
            ]);
        }

        $sellingPrice = ProductPriceRequest::normalizeDecimal($request->validated('selling_price'));
        $costPrice = ProductPriceRequest::normalizeDecimal($request->validated('cost_price'));

        $priceQuery = ProductPrice::query()
            ->where('product_id', $product->getKey())
            ->where('currency_code', $currency);

        if (! $priceQuery->exists()) {
            try {
                $price = DB::transaction(function () use ($product, $currency, $sellingPrice, $costPrice): ProductPrice {
                    $price = new ProductPrice;
                    $price->product_id = $product->getKey();
                    $price->currency_code = $currency;
                    $price->selling_price = $sellingPrice;
                    $price->cost_price = $costPrice;
                    $price->price_version = 1;
                    $price->save();

                    return $price;
                }, 3);
            } catch (QueryException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) === 1062
                    && str_contains((string) ($exception->errorInfo[2] ?? ''), 'product_prices_product_id_currency_code_unique')) {
                    throw new ProductPriceConflictException(previous: $exception);
                }

                throw $exception;
            }

            $created = true;
        } else {
            $price = DB::transaction(function () use ($product, $currency, $sellingPrice, $costPrice): ProductPrice {
                $price = ProductPrice::query()
                    ->where('product_id', $product->getKey())
                    ->where('currency_code', $currency)
                    ->lockForUpdate()
                    ->firstOrFail();

                if (ProductPriceRequest::normalizeDecimal($price->selling_price) !== $sellingPrice) {
                    $price->price_version = (int) $price->price_version + 1;
                    $price->selling_price = $sellingPrice;
                }
                $price->cost_price = $costPrice;
                $price->save();

                return $price;
            }, 3);

            $created = false;
        }

        $resource = ProductPriceResource::make($price);

        return $resource->response()->setStatusCode($created ? 201 : 200);
    }

    public function index(
        Request $request,
        RoleAbilityMap $roleAbilityMap,
        RoleSetRules $roleSetRules,
        InventoryAvailabilityReader $inventoryAvailabilityReader,
    ): array|JsonResponse {
        $this->rejectUnknownQueryParameters($request, ['page', 'per_page']);
        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $user = $request->user();
        $effectiveRoles = $user instanceof User
            ? $roleSetRules->effectiveRoleNames($user->roles()->pluck('role_name')->all())
            : [];
        $query = Product::query()->with(['category', 'prices']);
        $isCustomerCatalogue = false;

        if ($user instanceof User && $effectiveRoles !== []) {
            Gate::authorize('viewAny', Product::class);
            $query->visibleTo($user, $roleAbilityMap);

            if (in_array('Customer', $effectiveRoles, true)) {
                $isCustomerCatalogue = true;
                $currency = config("country_currency.{$user->account_country}");
                $query->where('is_active', true)
                    ->whereHas('category', fn ($category) => $category->where('is_active', true))
                    ->whereHas('prices', fn ($price) => $price->where('currency_code', $currency));
            }
        } else {
            $query->where('is_active', true)
                ->whereHas('category', fn ($category) => $category->where('is_active', true));
        }

        $paginator = $query->orderBy('id')->paginate(
            (int) ($validated['per_page'] ?? 20),
            ['*'],
            'page',
            (int) ($validated['page'] ?? 1),
        );
        $products = $paginator->items();

        if ($isCustomerCatalogue) {
            $availabilityStatuses = $inventoryAvailabilityReader->availabilityStatusesFor(
                array_map(fn (Product $product) => $product->getKey(), $products),
            );

            foreach ($products as $product) {
                $product->setAttribute(
                    'catalogue_availability_status',
                    $availabilityStatuses[(string) $product->getKey()],
                );
            }
        }

        $data = array_map(
            static fn (Product $product): array => (new ProductResource($product, $effectiveRoles))->resolve($request),
            $products,
        );

        return [
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ];
    }

    public function show(
        Request $request,
        string $productId,
        RoleAbilityMap $roleAbilityMap,
        RoleSetRules $roleSetRules,
        InventoryAvailabilityReader $inventoryAvailabilityReader,
    ): JsonResponse {
        $product = $this->findVisibleProduct(
            $request,
            $productId,
            $roleAbilityMap,
            $roleSetRules,
            $inventoryAvailabilityReader,
        );

        if (! $product) {
            return $this->productNotFound();
        }

        return (new ProductResource($product))->response();
    }

    public function showImage(
        Request $request,
        string $productId,
        RoleAbilityMap $roleAbilityMap,
        RoleSetRules $roleSetRules,
        InventoryAvailabilityReader $inventoryAvailabilityReader,
        ProductImageService $productImageService,
    ): BinaryFileResponse|JsonResponse {
        $this->rejectUnknownQueryParameters($request, ['v']);

        $product = $this->findVisibleProduct(
            $request,
            $productId,
            $roleAbilityMap,
            $roleSetRules,
            $inventoryAvailabilityReader,
        );

        if (! $product) {
            return $this->productNotFound();
        }

        $resolved = $productImageService->resolveReadableImage($product->image_reference);

        if ($resolved === null) {
            return ApiErrorResponse::make(
                'NOT_FOUND',
                'The requested product image was not found.',
                404,
            );
        }

        $response = new BinaryFileResponse(
            $resolved['path'],
            200,
            [
                'Content-Type' => $resolved['mime'],
                'Content-Disposition' => 'inline',
                'X-Content-Type-Options' => 'nosniff',
            ],
            false,
            null,
            false,
            false,
        );

        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    public function uploadImage(
        UploadProductImageRequest $request,
        Product $product,
        ProductImageService $productImageService,
    ): JsonResponse {
        Gate::authorize('update', $product);

        $updatedProduct = $productImageService->upload(
            $product,
            $request->imageFile(),
        );

        return (new ProductResource($updatedProduct))->response()->setStatusCode(200);
    }

    public function deleteImage(
        Request $request,
        Product $product,
        ProductImageService $productImageService,
    ): JsonResponse {
        $this->rejectUnknownRequestFields($request, []);
        Gate::authorize('update', $product);

        $updatedProduct = $productImageService->delete($product);

        return (new ProductResource($updatedProduct))->response()->setStatusCode(200);
    }

    public function store(ProductRequest $request): JsonResponse
    {
        Gate::authorize('create', Product::class);

        try {
            $sku = $request->validated('sku');
            if (Product::query()->whereRaw('sku_key = CAST(LOWER(CONVERT(? USING utf8mb4) COLLATE utf8mb4_0900_as_ci) AS BINARY)', [$sku])->exists()) {
                throw new ProductSkuConflictException;
            }

            $product = DB::transaction(function () use ($request): Product {
                $this->lockActiveCategory($request->validated('category_id'));
                $product = new Product;
                $product->name = $request->validated('name');
                $product->sku = $request->validated('sku');
                $product->description = $request->validated('description');
                $product->category_id = $request->validated('category_id');
                $product->image_reference = $request->validated('image_reference');
                $product->is_active = true;
                $product->save();

                return $product->load(['category', 'prices']);
            });
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062
                && preg_match("/ for key '(?:[^']*\\.)?products_sku_key_unique'\\z/", (string) ($exception->errorInfo[2] ?? ''))) {
                throw new ProductSkuConflictException(previous: $exception);
            }
            throw $exception;
        }

        return (new ProductResource($product))->response()->setStatusCode(201);
    }

    public function update(
        ProductUpdateRequest $request,
        Product $product,
        ProductImageService $productImageService,
    ): JsonResponse {
        Gate::authorize('update', $product);

        $product = DB::transaction(function () use ($request, $product, $productImageService): Product {
            $product = Product::query()->lockForUpdate()->findOrFail($product->getKey());
            $categoryId = $request->validated('category_id');
            if ((string) $product->category_id !== (string) (int) $categoryId) {
                $this->lockActiveCategory($categoryId);
            }

            $previousImageReference = $product->image_reference;
            $newImageReference = $request->validated('image_reference');

            $product->name = $request->validated('name');
            $product->description = $request->validated('description');
            $product->category_id = $categoryId;
            $product->image_reference = $newImageReference;
            $product->save();

            if (
                $previousImageReference !== null
                && $previousImageReference !== $newImageReference
                && ProductImageService::isManagedKey($previousImageReference)
            ) {
                DB::afterCommit(function () use ($productImageService, $previousImageReference): void {
                    $productImageService->deleteManagedFileQuietly($previousImageReference);
                });
            }

            return $product->load(['category', 'prices']);
        });

        return (new ProductResource($product))->response();
    }

    public function archive(Request $request, Product $product): JsonResponse
    {
        $this->rejectUnknownRequestFields($request, []);
        Gate::authorize('archive', $product);

        DB::transaction(function () use ($product): void {
            $product = Product::query()->lockForUpdate()->findOrFail($product->getKey());
            if (! $product->is_active) {
                return;
            }
            $product->is_active = false;
            $product->save();
        });

        return (new ProductResource($product->fresh(['category', 'prices'])))->response();
    }

    public function reactivate(Request $request, Product $product): JsonResponse
    {
        $this->rejectUnknownRequestFields($request, []);
        Gate::authorize('reactivate', $product);

        DB::transaction(function () use ($product): void {
            $product = Product::query()->lockForUpdate()->findOrFail($product->getKey());
            if ($product->is_active) {
                return;
            }
            $category = Category::query()->lockForUpdate()->findOrFail($product->category_id);
            if (! $category->is_active) {
                throw new ProductReactivationConflictException;
            }
            $product->is_active = true;
            $product->save();
        });

        return (new ProductResource($product->fresh(['category', 'prices'])))->response();
    }

    private function findManagementProduct(string $productId): ?Product
    {
        return Product::query()->with(['category', 'prices'])->whereStrictId($productId)->first();
    }

    private function lockActiveCategory(int|string $categoryId): void
    {
        $category = Category::query()->lockForUpdate()->find($categoryId);
        if (! $category || ! $category->is_active) {
            throw ValidationException::withMessages([
                'category_id' => 'The selected category must be active.',
            ]);
        }
    }

    private function findVisibleProduct(
        Request $request,
        string $productId,
        RoleAbilityMap $roleAbilityMap,
        RoleSetRules $roleSetRules,
        InventoryAvailabilityReader $inventoryAvailabilityReader,
    ): ?Product {
        $product = $this->findManagementProduct($productId);
        if (! $product) {
            return null;
        }

        $user = $request->user();
        if (! $user instanceof User) {
            if (! $product->is_active || ! $product->category->is_active) {
                return null;
            }

            return $product;
        }

        $roleNames = $user->roles()->pluck('role_name')->all();
        $effectiveRoles = $roleSetRules->effectiveRoleNames($roleNames);

        if ($effectiveRoles === []) {
            if (! $product->is_active || ! $product->category->is_active) {
                return null;
            }

            return $product;
        }

        Gate::authorize('view', $product);
        if (in_array('Customer', $effectiveRoles, true)) {
            $currency = config("country_currency.{$user->account_country}");
            if (! $product->is_active
                || ! $product->category->is_active
                || ! $product->prices->contains('currency_code', $currency)) {
                return null;
            }

            $availabilityStatuses = $inventoryAvailabilityReader->availabilityStatusesFor([
                $product->getKey(),
            ]);
            $product->setAttribute(
                'catalogue_availability_status',
                $availabilityStatuses[(string) $product->getKey()],
            );
        } elseif (! $roleAbilityMap->allows($effectiveRoles, 'products.view')) {
            return null;
        }

        return $product;
    }

    private function productNotFound(): JsonResponse
    {
        return ApiErrorResponse::make(
            'NOT_FOUND',
            'The requested product was not found.',
            404,
        );
    }
}
