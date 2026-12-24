<?php

namespace App\Http\Controllers;

use App\Http\Requests\InventoryTransactionHistoryRequest;
use App\Http\Requests\ReverseInventoryTransactionRequest;
use App\Http\Requests\StockAdjustmentRequest;
use App\Http\Requests\StockMovementRequest;
use App\Http\Resources\InventoryResource;
use App\Http\Resources\InventoryTransactionResource;
use App\Http\Responses\ApiErrorResponse;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\User;
use App\Services\InventoryMovementService;
use App\Services\ManualReversalService;
use App\Services\StockAdjustmentService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InventoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->rejectUnknownQueryParameters($request, ['page', 'per_page']);

        $validated = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $paginator = Inventory::query()
            ->with('product')
            ->orderBy('product_id')
            ->paginate(
                (int) ($validated['per_page'] ?? 20),
                ['*'],
                'page',
                (int) ($validated['page'] ?? 1),
            );

        return response()->json([
            'data' => InventoryResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(Request $request, string $productId): JsonResponse
    {
        $product = Product::query()
            ->with('inventory')
            ->whereStrictId($productId)
            ->first();

        if (! $product || ! $product->inventory) {
            return $this->inventoryNotFound();
        }

        $inventory = $product->inventory;
        $inventory->setRelation('product', $product);

        return (new InventoryResource($inventory))->response();
    }

    public function transactions(InventoryTransactionHistoryRequest $request): JsonResponse
    {
        $query = InventoryTransaction::query()
            ->with(['inventory.product', 'user']);

        $productId = $request->productId();
        if ($productId !== null) {
            $query->whereHas('inventory', function ($inventoryQuery) use ($productId): void {
                $inventoryQuery->whereRaw('inventories.product_id = CAST(? AS UNSIGNED)', [$productId]);
            });
        }

        $transactionType = $request->transactionType();
        if ($transactionType !== null) {
            $query->where('transaction_type', $transactionType);
        }

        $movementDirection = $request->movementDirection();
        if ($movementDirection !== null) {
            $query->where('movement_direction', $movementDirection);
        }

        $referenceNumber = $request->referenceNumber();
        if ($referenceNumber !== null) {
            $query->where('reference_number', $referenceNumber);
        }

        $dateFrom = $request->dateFrom();
        if ($dateFrom !== null) {
            $startUtc = CarbonImmutable::createFromFormat('!Y-m-d', $dateFrom, 'UTC')
                ->format('Y-m-d H:i:s.u');
            $query->where('created_at', '>=', $startUtc);
        }

        $dateTo = $request->dateTo();
        if ($dateTo !== null) {
            $exclusiveEndUtc = CarbonImmutable::createFromFormat('!Y-m-d', $dateTo, 'UTC')
                ->addDay()
                ->format('Y-m-d H:i:s.u');
            $query->where('created_at', '<', $exclusiveEndUtc);
        }

        $paginator = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(
                $request->perPage(),
                ['*'],
                'page',
                $request->pageNumber(),
            );

        return response()->json([
            'data' => InventoryTransactionResource::collection($paginator->items())->resolve($request),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function adjust(
        StockAdjustmentRequest $request,
        StockAdjustmentService $stockAdjustmentService,
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();

        $result = $stockAdjustmentService->adjust(
            $actor,
            $request->productId(),
            (int) $request->validated('quantity'),
            (string) $request->validated('reason'),
            (string) $request->validated('idempotency_key'),
        );

        return response()->json([
            'data' => [
                'inventory' => (new InventoryResource($result->inventory))->resolve($request),
                'transaction' => (new InventoryTransactionResource($result->transaction))->resolve($request),
            ],
        ], $result->replayed ? 200 : 201);
    }

    public function stockIn(
        StockMovementRequest $request,
        InventoryMovementService $inventoryMovementService,
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();

        $result = $inventoryMovementService->stockIn(
            $actor,
            $request->productId(),
            (int) $request->validated('quantity'),
            (string) $request->validated('reason'),
            (string) $request->validated('idempotency_key'),
        );

        return response()->json([
            'data' => [
                'inventory' => (new InventoryResource($result->inventory))->resolve($request),
                'transaction' => (new InventoryTransactionResource($result->transaction))->resolve($request),
            ],
        ], $result->replayed ? 200 : 201);
    }

    public function stockOut(
        StockMovementRequest $request,
        InventoryMovementService $inventoryMovementService,
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();

        $result = $inventoryMovementService->stockOut(
            $actor,
            $request->productId(),
            (int) $request->validated('quantity'),
            (string) $request->validated('reason'),
            (string) $request->validated('idempotency_key'),
        );

        return response()->json([
            'data' => [
                'inventory' => (new InventoryResource($result->inventory))->resolve($request),
                'transaction' => (new InventoryTransactionResource($result->transaction))->resolve($request),
            ],
        ], $result->replayed ? 200 : 201);
    }

    public function reverse(
        ReverseInventoryTransactionRequest $request,
        ManualReversalService $manualReversalService,
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();

        $result = $manualReversalService->reverse(
            $actor,
            $request->transactionId(),
            (string) $request->validated('reason'),
            (string) $request->validated('idempotency_key'),
        );

        return (new InventoryTransactionResource($result->reversalTransaction))
            ->response()
            ->setStatusCode($result->replayed ? 200 : 201);
    }

    private function inventoryNotFound(): JsonResponse
    {
        return ApiErrorResponse::make(
            'NOT_FOUND',
            'The requested inventory record was not found.',
            404,
        );
    }
}
