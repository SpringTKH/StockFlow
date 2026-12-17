<?php

use App\Http\Controllers\AuthenticationController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\RegistrationController;
use App\Http\Controllers\RoleAssignmentController;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'application' => 'StockFlow',
    ]);
});

Route::post('/register', RegistrationController::class)
    ->middleware('throttle:register');
Route::post('/login', [AuthenticationController::class, 'login'])
    ->middleware('throttle:login');

Route::get('/categories', [CategoryController::class, 'index']);
Route::get('/categories/{category}', [CategoryController::class, 'show']);
Route::get('/products', [ProductController::class, 'index']);
Route::get('/products/{productId}', [ProductController::class, 'show']);
Route::get('/products/{productId}/prices', [ProductController::class, 'prices']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthenticationController::class, 'me']);
    Route::post('/logout', [AuthenticationController::class, 'logout']);
    Route::put('/users/{userId}/roles', RoleAssignmentController::class)
        ->whereNumber('userId')
        ->can('replaceRoles', User::class);

    Route::post('/categories', [CategoryController::class, 'store'])
        ->can('create', Category::class);
    Route::put('/categories/{category}', [CategoryController::class, 'update'])
        ->can('update', 'category');
    Route::patch('/categories/{category}/archive', [CategoryController::class, 'archive'])
        ->can('archive', 'category');
    Route::patch('/categories/{category}/reactivate', [CategoryController::class, 'reactivate'])
        ->can('reactivate', 'category');

    Route::post('/products', [ProductController::class, 'store'])
        ->can('create', Product::class);
    Route::put('/products/{product}', [ProductController::class, 'update'])
        ->can('update', 'product');
    Route::patch('/products/{product}/archive', [ProductController::class, 'archive'])
        ->can('archive', 'product');
    Route::patch('/products/{product}/reactivate', [ProductController::class, 'reactivate'])
        ->can('reactivate', 'product');
    Route::put('/products/{product}/prices/{currency}', [ProductController::class, 'putPrice'])
        ->can('managePrices', 'product');

    Route::get('/inventory', [InventoryController::class, 'index'])
        ->can('viewAny', Inventory::class);
    Route::get('/inventory/transactions', [InventoryController::class, 'transactions'])
        ->can('viewAny', Inventory::class);
    Route::post('/inventory/transactions/{transactionId}/reverse', [InventoryController::class, 'reverse'])
        ->can('reverseManual', Inventory::class);
    Route::get('/inventory/{productId}', [InventoryController::class, 'show'])
        ->can('viewAny', Inventory::class);

    Route::get('/orders', [OrderController::class, 'index'])
        ->can('viewAny', Order::class);
    Route::get('/orders/{orderId}', [OrderController::class, 'show'])
        ->can('viewAny', Order::class);
    Route::patch('/orders/{orderId}/status', [OrderController::class, 'updateStatus'])
        ->can('advanceStatus', Order::class);
    Route::post('/orders/{orderId}/cancel', [OrderController::class, 'cancel'])
        ->can('cancel', Order::class);
});
