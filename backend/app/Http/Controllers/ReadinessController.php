<?php

namespace App\Http\Controllers;

use App\Services\ReadinessCheckService;
use Illuminate\Http\JsonResponse;

class ReadinessController extends Controller
{
    public function __invoke(ReadinessCheckService $readinessCheckService): JsonResponse
    {
        if ($readinessCheckService->isReady()) {
            return response()
                ->json(['status' => 'ready'], 200)
                ->header('Cache-Control', 'no-store');
        }

        return response()
            ->json(['status' => 'unavailable'], 503)
            ->header('Cache-Control', 'no-store');
    }
}
