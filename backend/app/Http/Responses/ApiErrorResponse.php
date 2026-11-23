<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;

final class ApiErrorResponse
{
    /**
     * @param  array<string, array<int, string>>  $errors
     */
    public static function make(
        string $code,
        string $message,
        int $status,
        array $errors = [],
    ): JsonResponse {
        $error = [
            'code' => $code,
            'message' => $message,
        ];

        if ($errors !== []) {
            $error['errors'] = $errors;
        }

        return response()->json(['error' => $error], $status);
    }
}
