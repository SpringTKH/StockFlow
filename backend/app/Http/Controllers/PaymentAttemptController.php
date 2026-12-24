<?php

namespace App\Http\Controllers;

use App\Http\Requests\CreatePaymentAttemptRequest;
use App\Http\Requests\OrderShowRequest;
use App\Http\Requests\SimulatePaymentFailureRequest;
use App\Http\Requests\SimulatePaymentSuccessRequest;
use App\Http\Resources\PaymentAttemptResource;
use App\Models\User;
use App\Services\PaymentSimulationService;
use Illuminate\Http\JsonResponse;

class PaymentAttemptController extends Controller
{
    public function index(
        OrderShowRequest $request,
        PaymentSimulationService $service,
    ): JsonResponse {
        $this->rejectUnknownQueryParameters($request, []);

        /** @var User $actor */
        $actor = $request->user();
        $entries = $service->listForOrder($actor, $request->orderId());

        $data = array_map(
            static fn (array $entry): array => (new PaymentAttemptResource(
                $entry['attempt'],
                $entry['attempt_number'],
            ))->resolve($request),
            $entries,
        );

        return response()->json(['data' => $data]);
    }

    public function store(
        CreatePaymentAttemptRequest $request,
        PaymentSimulationService $service,
    ): JsonResponse {
        $this->rejectUnknownQueryParameters($request, []);

        /** @var User $customer */
        $customer = $request->user();

        $result = $service->createAttempt(
            customer: $customer,
            orderId: $request->orderId(),
            method: $request->paymentMethod(),
            idempotencyKey: $request->idempotencyKey(),
        );

        return (new PaymentAttemptResource($result->attempt, $result->attemptNumber))
            ->response()
            ->setStatusCode($result->replayed ? 200 : 201);
    }

    public function simulateSuccess(
        SimulatePaymentSuccessRequest $request,
        PaymentSimulationService $service,
    ): JsonResponse {
        $this->rejectUnknownQueryParameters($request, []);

        /** @var User $customer */
        $customer = $request->user();

        $result = $service->simulateSuccess(
            customer: $customer,
            orderId: $request->orderId(),
            attemptId: $request->attemptId(),
        );

        return response()->json([
            'data' => (new PaymentAttemptResource($result->attempt, $result->attemptNumber))->resolve($request),
            'meta' => [
                'finalization_status' => $result->finalized ? 'finalized' : 'pending_finalization',
            ],
        ], $result->finalized ? 200 : 202);
    }

    public function simulateFailure(
        SimulatePaymentFailureRequest $request,
        PaymentSimulationService $service,
    ): JsonResponse {
        $this->rejectUnknownQueryParameters($request, []);

        /** @var User $customer */
        $customer = $request->user();

        $result = $service->simulateFailure(
            customer: $customer,
            orderId: $request->orderId(),
            attemptId: $request->attemptId(),
            failureReason: $request->failureReason(),
        );

        return response()->json([
            'data' => (new PaymentAttemptResource($result['attempt'], $result['attempt_number']))->resolve($request),
        ], 200);
    }
}
