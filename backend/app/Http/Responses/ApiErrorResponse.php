<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;

final class ApiErrorResponse
{
    /**
     * @param  array<string, array<int, string>>  $errors
     * @param  array<string, mixed>  $details
     */
    public static function make(
        string $code,
        string $message,
        int $status,
        array $errors = [],
        array $details = [],
    ): JsonResponse {
        $error = [
            'code' => $code,
            'message' => $message,
        ];

        if ($errors !== []) {
            $error['errors'] = $errors;
        }

        if ($details !== []) {
            $error['details'] = $details;
        }

        return response()->json(['error' => $error], $status);
    }
}
