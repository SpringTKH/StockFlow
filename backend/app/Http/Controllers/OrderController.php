<?php

namespace App\Http\Controllers;

use App\Http\Requests\CheckoutRequest;
use App\Http\Requests\OrderCancellationRequest;
use App\Http\Requests\OrderIndexRequest;
use App\Http\Requests\OrderShowRequest;
use App\Http\Requests\OrderStatusTransitionRequest;
use App\Http\Resources\OrderResource;
use App\Http\Resources\StaffOrderFulfilmentResource;
use App\Http\Responses\ApiErrorResponse;
use App\Models\Order;
use App\Models\User;
use App\Services\CheckoutService;
use App\Services\OrderCancellationService;
use App\Services\OrderStatusTransitionService;
use App\Support\RoleSetRules;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class OrderController extends Controller
{
    public function index(
        OrderIndexRequest $request,
        RoleSetRules $roleSetRules,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        $effectiveRoles = $roleSetRules->effectiveRoleNames(
            $user->roles()->pluck('role_name')->all(),
        );

        $query = Order::query();

        if ($effectiveRoles === ['Customer']) {
            $customerId = (string) ($user->getAttributes()[$user->getKeyName()] ?? $user->getKey());
            $query->whereRaw('orders.customer_id = CAST(? AS UNSIGNED)', [$customerId]);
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

        $data = array_map(
            static fn (Order $order): array => (new OrderResource($order, $effectiveRoles, includeDetails: false))
                ->resolve($request),
            $paginator->items(),
        );

        return response()->json([
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function show(
        OrderShowRequest $request,
        RoleSetRules $roleSetRules,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        $effectiveRoles = $roleSetRules->effectiveRoleNames(
            $user->roles()->pluck('role_name')->all(),
        );

        $isAdminOrManager = in_array('Admin', $effectiveRoles, true) || in_array('Manager', $effectiveRoles, true);
        $isStaff = $effectiveRoles === ['Staff'];
        $isCustomer = $effectiveRoles === ['Customer'];

        $eagerLoads = [];
        if ($isAdminOrManager || $isCustomer) {
            $eagerLoads = [
                'items' => static function (HasMany $itemsQuery): void {
                    $itemsQuery->orderBy('id');
                },
                'addressSnapshot',
            ];
        } elseif ($isStaff) {
            $eagerLoads = [
                'items' => static function (HasMany $itemsQuery): void {
                    $itemsQuery->orderBy('id');
                },
            ];
        }

        $query = Order::query()
            ->with($eagerLoads)
            ->whereRaw('orders.id = CAST(? AS UNSIGNED)', [$request->orderId()]);

        if ($isCustomer) {
            $customerId = (string) ($user->getAttributes()[$user->getKeyName()] ?? $user->getKey());
            $query->whereRaw('orders.customer_id = CAST(? AS UNSIGNED)', [$customerId]);
        }

        $order = $query->first();

        if (! $order || ! Gate::forUser($user)->allows('view', $order)) {
            return $this->orderNotFound();
        }

        return (new OrderResource($order, $effectiveRoles, includeDetails: true))->response();
    }

    public function fulfilment(OrderShowRequest $request): JsonResponse
    {
        $order = Order::query()
            ->with([
                'items' => static function (HasMany $itemsQuery): void {
                    $itemsQuery->orderBy('id');
                },
                'addressSnapshot',
            ])
            ->whereRaw('orders.id = CAST(? AS UNSIGNED)', [$request->orderId()])
            ->first();

        if (! $order) {
            return $this->orderNotFound();
        }

        return (new StaffOrderFulfilmentResource($order))->response();
    }

    public function checkout(
        CheckoutRequest $request,
        CheckoutService $checkoutService,
        RoleSetRules $roleSetRules,
    ): JsonResponse {
        /** @var User $customer */
        $customer = $request->user();
        $effectiveRoles = $roleSetRules->effectiveRoleNames(
            $customer->roles()->pluck('role_name')->all(),
        );

        $result = $checkoutService->checkout(
            customer: $customer,
            idempotencyKey: $request->idempotencyKey(),
            shippingAddressId: $request->shippingAddressId(),
            priceVersions: $request->priceVersions(),
        );

        return (new OrderResource($result->order, $effectiveRoles, includeDetails: true))
            ->response()
            ->setStatusCode($result->replayed ? 200 : 201);
    }

    public function updateStatus(
        OrderStatusTransitionRequest $request,
        OrderStatusTransitionService $transitionService,
        RoleSetRules $roleSetRules,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        $effectiveRoles = $roleSetRules->effectiveRoleNames(
            $user->roles()->pluck('role_name')->all(),
        );

        $order = $transitionService->transition(
            $request->orderId(),
            $request->targetStatus(),
        );

        $order->load([
            'items' => static function (HasMany $itemsQuery): void {
                $itemsQuery->orderBy('id');
            },
            'addressSnapshot',
        ]);

        return (new OrderResource($order, $effectiveRoles, includeDetails: true))->response();
    }

    public function cancel(
        OrderCancellationRequest $request,
        OrderCancellationService $cancellationService,
        RoleSetRules $roleSetRules,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        $effectiveRoles = $roleSetRules->effectiveRoleNames(
            $user->roles()->pluck('role_name')->all(),
        );

        $order = $cancellationService->cancel(
            $user,
            $request->orderId(),
            $request->cancellationReason(),
        );

        $isAdminOrManager = in_array('Admin', $effectiveRoles, true) || in_array('Manager', $effectiveRoles, true);
        $isCustomer = $effectiveRoles === ['Customer'];

        $eagerLoads = [
            'items' => static function (HasMany $itemsQuery): void {
                $itemsQuery->orderBy('id');
            },
        ];

        if ($isAdminOrManager || $isCustomer) {
            $eagerLoads[] = 'addressSnapshot';
        }

        $order->load($eagerLoads);

        return (new OrderResource($order, $effectiveRoles, includeDetails: true))->response();
    }

    private function orderNotFound(): JsonResponse
    {
        return ApiErrorResponse::make(
            'NOT_FOUND',
            'The requested order was not found.',
            404,
        );
    }
}
