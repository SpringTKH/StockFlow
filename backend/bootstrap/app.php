<?php

use App\Exceptions\CategoryNameConflictException;
use App\Exceptions\ProductPriceConflictException;
use App\Exceptions\ProductReactivationConflictException;
use App\Exceptions\ProductSkuConflictException;
use App\Http\Responses\ApiErrorResponse;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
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
                $message = $exception->getModel() === Category::class
                    ? 'The requested category was not found.'
                    : ($exception->getModel() === Product::class
                        ? 'The requested product was not found.'
                        : 'The requested user was not found.');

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

            if ($exception instanceof DomainException) {
                return ApiErrorResponse::make(
                    'CONFLICT',
                    'The role assignment conflicts with a system constraint.',
                    409,
                );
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
                                : 'The requested user was not found.'),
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
