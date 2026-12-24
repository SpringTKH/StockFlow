<?php

namespace App\Http\Controllers;

use App\Http\Requests\SavedAddressActionRequest;
use App\Http\Requests\SavedAddressRequest;
use App\Http\Resources\SavedAddressResource;
use App\Models\User;
use App\Services\SavedAddressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class SavedAddressController extends Controller
{
    public function index(
        Request $request,
        SavedAddressService $savedAddressService,
    ): JsonResponse {
        $this->rejectUnknownQueryParameters($request, []);

        /** @var User $customer */
        $customer = $request->user();

        $addresses = $savedAddressService->listForCustomer($customer);

        return response()->json([
            'data' => SavedAddressResource::collection($addresses)->resolve($request),
        ]);
    }

    public function store(
        SavedAddressRequest $request,
        SavedAddressService $savedAddressService,
    ): JsonResponse {
        /** @var User $customer */
        $customer = $request->user();

        $address = $savedAddressService->create($customer, $request->normalizedPayload());

        return (new SavedAddressResource($address))
            ->response()
            ->setStatusCode(201);
    }

    public function update(
        SavedAddressRequest $request,
        SavedAddressService $savedAddressService,
    ): JsonResponse {
        /** @var User $customer */
        $customer = $request->user();

        $address = $savedAddressService->update(
            $customer,
            $request->addressId(),
            $request->normalizedPayload(),
        );

        return (new SavedAddressResource($address))->response();
    }

    public function setDefault(
        SavedAddressActionRequest $request,
        SavedAddressService $savedAddressService,
    ): JsonResponse {
        /** @var User $customer */
        $customer = $request->user();

        $address = $savedAddressService->setDefault($customer, $request->addressId());

        return (new SavedAddressResource($address))->response();
    }

    public function destroy(
        SavedAddressActionRequest $request,
        SavedAddressService $savedAddressService,
    ): Response {
        /** @var User $customer */
        $customer = $request->user();

        $savedAddressService->delete($customer, $request->addressId());

        return response()->noContent();
    }
}
