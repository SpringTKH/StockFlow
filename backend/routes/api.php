<?php

use App\Http\Controllers\AuthenticationController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\PaymentAttemptController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ReadinessController;
use App\Http\Controllers\RegistrationController;
use App\Http\Controllers\RoleAssignmentController;
use App\Http\Controllers\SavedAddressController;
use App\Models\Cart;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\PaymentAttempt;
use App\Models\Product;
use App\Models\SavedAddress;
use App\Models\User;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'application' => 'StockFlow',
    ]);
});
Route::get('/ready', ReadinessController::class);

Route::post('/register', RegistrationController::class)
    ->middleware('throttle:register');
Route::post('/login', [AuthenticationController::class, 'login'])
    ->middleware('throttle:login');

Route::get('/categories', [CategoryController::class, 'index']);
Route::get('/categories/{category}', [CategoryController::class, 'show']);
Route::get('/products', [ProductController::class, 'index']);
Route::get('/products/{productId}', [ProductController::class, 'show']);
Route::get('/products/{productId}/image', [ProductController::class, 'showImage']);
Route::get('/products/{productId}/prices', [ProductController::class, 'prices']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthenticationController::class, 'me']);
    Route::patch('/me/account-country', [AuthenticationController::class, 'updateAccountCountry'])
        ->can('updateOwnAccountCountry', User::class);
    Route::post('/logout', [AuthenticationController::class, 'logout']);
    Route::put('/users/{userId}/roles', RoleAssignmentController::class)
        ->whereNumber('userId')
        ->can('replaceRoles', User::class);

    Route::get('/saved-addresses', [SavedAddressController::class, 'index'])
        ->can('viewAny', SavedAddress::class);
    Route::post('/saved-addresses', [SavedAddressController::class, 'store'])
        ->can('create', SavedAddress::class);
    Route::put('/saved-addresses/{addressId}', [SavedAddressController::class, 'update'])
        ->can('create', SavedAddress::class);
    Route::patch('/saved-addresses/{addressId}/default', [SavedAddressController::class, 'setDefault'])
        ->can('create', SavedAddress::class);
    Route::delete('/saved-addresses/{addressId}', [SavedAddressController::class, 'destroy'])
        ->can('create', SavedAddress::class);

    Route::get('/cart', [CartController::class, 'show'])
        ->can('view', Cart::class);
    Route::post('/cart/items', [CartController::class, 'addItem'])
        ->can('addItem', Cart::class);
    Route::patch('/cart/items/{cartItemId}', [CartController::class, 'updateItem'])
        ->can('updateItem', Cart::class);
    Route::delete('/cart/items/{cartItemId}', [CartController::class, 'removeItem'])
        ->can('removeItem', Cart::class);
    Route::delete('/cart/items', [CartController::class, 'clearItems'])
        ->can('clearItems', Cart::class);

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
    Route::post('/products/{product}/image', [ProductController::class, 'uploadImage'])
        ->can('update', 'product');
    Route::delete('/products/{product}/image', [ProductController::class, 'deleteImage'])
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
    Route::post('/inventory/{productId}/adjustments', [InventoryController::class, 'adjust'])
        ->can('adjust', Inventory::class);
    Route::post('/inventory/{productId}/stock-in', [InventoryController::class, 'stockIn'])
        ->can('stockIn', Inventory::class);
    Route::post('/inventory/{productId}/stock-out', [InventoryController::class, 'stockOut'])
        ->can('stockOut', Inventory::class);
    Route::get('/inventory/{productId}', [InventoryController::class, 'show'])
        ->can('viewAny', Inventory::class);

    Route::get('/orders', [OrderController::class, 'index'])
        ->can('viewAny', Order::class);
    Route::post('/orders/checkout', [OrderController::class, 'checkout'])
        ->can('create', Order::class);
    Route::get('/orders/{orderId}', [OrderController::class, 'show'])
        ->can('viewAny', Order::class);
    Route::get('/staff/orders/{orderId}/fulfilment', [OrderController::class, 'fulfilment'])
        ->can('viewStaffFulfillment', Order::class);
    Route::patch('/orders/{orderId}/status', [OrderController::class, 'updateStatus'])
        ->can('advanceStatus', Order::class);
    Route::post('/orders/{orderId}/cancel', [OrderController::class, 'cancel'])
        ->can('cancel', Order::class);
    Route::get('/orders/{orderId}/payments', [PaymentAttemptController::class, 'index'])
        ->can('viewForOrder', PaymentAttempt::class);
    Route::post('/orders/{orderId}/payments', [PaymentAttemptController::class, 'store'])
        ->can('processForOrder', PaymentAttempt::class);
    Route::post('/orders/{orderId}/payments/{attemptId}/simulate-success', [PaymentAttemptController::class, 'simulateSuccess'])
        ->can('processForOrder', PaymentAttempt::class);
    Route::post('/orders/{orderId}/payments/{attemptId}/simulate-failure', [PaymentAttemptController::class, 'simulateFailure'])
        ->can('processForOrder', PaymentAttempt::class);
});
