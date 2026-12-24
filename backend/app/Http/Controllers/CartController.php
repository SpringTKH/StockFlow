<?php

namespace App\Http\Controllers;

use App\Http\Requests\AddCartItemRequest;
use App\Http\Requests\CartItemActionRequest;
use App\Http\Requests\UpdateCartItemRequest;
use App\Models\User;
use App\Services\CartService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class CartController extends Controller
{
    public function show(
        Request $request,
        CartService $cartService,
    ): JsonResponse {
        $this->rejectUnknownQueryParameters($request, []);

        /** @var User $customer */
        $customer = $request->user();

        return response()->json([
            'data' => $cartService->getActiveCartView($customer),
        ]);
    }

    public function addItem(
        AddCartItemRequest $request,
        CartService $cartService,
    ): JsonResponse {
        /** @var User $customer */
        $customer = $request->user();

        $cartView = $cartService->addItem(
            $customer,
            $request->productId(),
            $request->quantity(),
        );

        return response()->json(['data' => $cartView]);
    }

    public function updateItem(
        UpdateCartItemRequest $request,
        CartService $cartService,
    ): JsonResponse {
        /** @var User $customer */
        $customer = $request->user();

        $cartView = $cartService->updateItem(
            $customer,
            $request->cartItemId(),
            $request->quantity(),
        );

        return response()->json(['data' => $cartView]);
    }

    public function removeItem(
        CartItemActionRequest $request,
        CartService $cartService,
    ): Response {
        /** @var User $customer */
        $customer = $request->user();

        $cartService->removeItem($customer, $request->cartItemId());

        return response()->noContent();
    }

    public function clearItems(
        CartItemActionRequest $request,
        CartService $cartService,
    ): Response {
        /** @var User $customer */
        $customer = $request->user();

        $cartService->clearItems($customer);

        return response()->noContent();
    }
}
