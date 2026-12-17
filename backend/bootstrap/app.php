<?php

use App\Exceptions\CategoryNameConflictException;
use App\Exceptions\IdempotencyConflictException;
use App\Exceptions\InsufficientStockException;
use App\Exceptions\InvalidOrderStatusTransitionException;
use App\Exceptions\InvalidSalesDeductionException;
use App\Exceptions\OrderAlreadyCancelledException;
use App\Exceptions\OrderCancellationNotAllowedException;
use App\Exceptions\OrderPaymentNotPaidException;
use App\Exceptions\ProductPriceConflictException;
use App\Exceptions\ProductReactivationConflictException;
use App\Exceptions\ProductSkuConflictException;
use App\Exceptions\ReversalNotAllowedException;
use App\Exceptions\SalesDeductionAlreadyRestoredException;
use App\Exceptions\StockCapacityExceededException;
use App\Exceptions\TransactionAlreadyReversedException;
use App\Http\Responses\ApiErrorResponse;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\InventoryTransaction;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->redirectGuestsTo(
            fn (Request $request) => $request->is('api/*') ? null : route('login'),
        );
        $middleware->trimStrings(except: [
            'idempotency_key',
            fn (Request $request): bool => $request->isMethod('POST') && $request->is('api/products'),
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (Throwable $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            if ($exception instanceof ValidationException) {
                return ApiErrorResponse::make(
                    'VALIDATION_ERROR',
                    'The request is invalid.',
                    $exception->status,
                    $exception->errors(),
                );
            }

            if ($exception instanceof AuthenticationException) {
                return ApiErrorResponse::make('UNAUTHENTICATED', 'Authentication required.', 401);
            }

            if ($exception instanceof AuthorizationException) {
                return ApiErrorResponse::make('FORBIDDEN', 'Forbidden.', 403);
            }

            if ($exception instanceof ModelNotFoundException) {
                $message = match ($exception->getModel()) {
                    Category::class => 'The requested category was not found.',
                    Product::class => 'The requested product was not found.',
                    Inventory::class => 'The requested inventory record was not found.',
                    InventoryTransaction::class => 'The requested inventory transaction was not found.',
                    Order::class => 'The requested order was not found.',
                    default => 'The requested user was not found.',
                };

                return ApiErrorResponse::make('NOT_FOUND', $message, 404);
            }

            if ($exception instanceof CategoryNameConflictException) {
                return ApiErrorResponse::make(
                    'CONFLICT',
                    'An active Category already uses this name.',
                    409,
                );
            }

            if ($exception instanceof ProductSkuConflictException) {
                return ApiErrorResponse::make(
                    'CONFLICT',
                    'A Product already uses this SKU.',
                    409,
                );
            }

            if ($exception instanceof ProductReactivationConflictException) {
                return ApiErrorResponse::make(
                    'CONFLICT',
                    'The Product cannot be reactivated because its Category is archived.',
                    409,
                );
            }

            if ($exception instanceof ProductPriceConflictException) {
                return ApiErrorResponse::make(
                    'CONFLICT',
                    'The concurrent Product Price update conflicted.',
                    409,
                );
            }

            if ($exception instanceof ReversalNotAllowedException) {
                return ApiErrorResponse::make(
                    'REVERSAL_NOT_ALLOWED',
                    'This inventory transaction cannot be reversed.',
                    409,
                );
            }

            if ($exception instanceof TransactionAlreadyReversedException) {
                return ApiErrorResponse::make(
                    'ALREADY_REVERSED',
                    'This inventory transaction has already been reversed.',
                    409,
                );
            }

            if ($exception instanceof InsufficientStockException) {
                return ApiErrorResponse::make(
                    'INSUFFICIENT_STOCK',
                    'Insufficient inventory stock to complete this operation.',
                    409,
                );
            }

            if ($exception instanceof StockCapacityExceededException) {
                return ApiErrorResponse::make(
                    'STOCK_CAPACITY_EXCEEDED',
                    'The resulting inventory stock exceeds the maximum supported capacity.',
                    409,
                );
            }

            if ($exception instanceof IdempotencyConflictException) {
                return ApiErrorResponse::make(
                    'IDEMPOTENCY_CONFLICT',
                    'This idempotency key has already been used for a different request.',
                    409,
                );
            }

            if ($exception instanceof OrderPaymentNotPaidException) {
                return ApiErrorResponse::make(
                    'ORDER_PAYMENT_NOT_PAID',
                    'Order payment status must be Paid before advancing to Processing.',
                    409,
                );
            }

            if ($exception instanceof InvalidOrderStatusTransitionException) {
                return ApiErrorResponse::make(
                    'INVALID_ORDER_STATUS_TRANSITION',
                    'The requested order status transition is not allowed.',
                    409,
                );
            }

            if ($exception instanceof OrderAlreadyCancelledException) {
                return ApiErrorResponse::make(
                    'ORDER_ALREADY_CANCELLED',
                    'This order has already been cancelled.',
                    409,
                );
            }

            if ($exception instanceof OrderCancellationNotAllowedException) {
                return ApiErrorResponse::make(
                    'ORDER_CANCELLATION_NOT_ALLOWED',
                    'This order cannot be cancelled.',
                    409,
                );
            }

            if ($exception instanceof SalesDeductionAlreadyRestoredException) {
                return ApiErrorResponse::make(
                    'INVENTORY_RESTORATION_CONFLICT',
                    'Order inventory restoration could not be completed due to inconsistent transaction state.',
                    409,
                );
            }

            if ($exception instanceof InvalidSalesDeductionException) {
                return ApiErrorResponse::make(
                    'INVENTORY_RESTORATION_INVALID',
                    'Order inventory restoration could not be completed due to invalid transaction state.',
                    409,
                );
            }

            if ($exception instanceof DomainException) {
                return ApiErrorResponse::make(
                    'CONFLICT',
                    'The role assignment conflicts with a system constraint.',
                    409,
                );
            }

            if ($exception instanceof ThrottleRequestsException) {
                return ApiErrorResponse::make(
                    'TOO_MANY_REQUESTS',
                    'Too many requests. Please try again later.',
                    429,
                )->withHeaders($exception->getHeaders());
            }

            if ($exception instanceof HttpExceptionInterface) {
                return match ($exception->getStatusCode()) {
                    401 => ApiErrorResponse::make('UNAUTHENTICATED', 'Authentication required.', 401),
                    403 => ApiErrorResponse::make('FORBIDDEN', 'Forbidden.', 403),
                    404 => ApiErrorResponse::make(
                        'NOT_FOUND',
                        $request->is('api/categories/*')
                            ? 'The requested category was not found.'
                            : ($request->is('api/products/*')
                                ? 'The requested product was not found.'
                                : ($request->is('api/inventory/transactions/*')
                                    ? 'The requested inventory transaction was not found.'
                                    : ($request->is('api/inventory/*')
                                        ? 'The requested inventory record was not found.'
                                        : ($request->is('api/orders/*')
                                            ? 'The requested order was not found.'
                                            : 'The requested user was not found.')))),
                        404,
                    ),
                    409 => ApiErrorResponse::make(
                        'CONFLICT',
                        'The role assignment conflicts with a system constraint.',
                        409,
                    ),
                    422 => ApiErrorResponse::make('VALIDATION_ERROR', 'The request is invalid.', 422),
                    default => ApiErrorResponse::make(
                        'INTERNAL_ERROR',
                        'The request could not be completed.',
                        $exception->getStatusCode(),
                    ),
                };
            }

            return ApiErrorResponse::make(
                'INTERNAL_ERROR',
                'The request could not be completed.',
                500,
            );
        });
    })->create();
