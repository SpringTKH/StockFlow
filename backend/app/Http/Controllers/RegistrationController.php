<?php

namespace App\Http\Controllers;

use App\Http\Resources\CustomerProfileResource;
use App\Http\Responses\ApiErrorResponse;
use App\Models\Role;
use App\Models\User;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class RegistrationController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $this->rejectUnknownRequestFields($request, ['name', 'email', 'password', 'country']);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => [
                'required',
                'string',
                'min:12',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && strlen($value) > 72) {
                        $fail('The password must not exceed 72 bytes.');
                    }
                },
            ],
            'country' => ['required', 'string', Rule::in(array_keys(config('country_currency')))],
        ]);

        try {
            $result = DB::transaction(function () use ($validated): array {
                $customerRole = Role::query()
                    ->where('role_name', 'Customer')
                    ->first();

                if ($customerRole === null) {
                    return ['status' => 'role_missing'];
                }

                if (User::query()->where('email', $validated['email'])->exists()) {
                    return ['status' => 'email_exists'];
                }

                $user = new User;
                $user->name = $validated['name'];
                $user->email = $validated['email'];
                $user->password = $validated['password'];
                $user->account_country = $validated['country'];
                $user->save();
                $user->roles()->attach($customerRole->getKey());

                return ['status' => 'created', 'user' => $user];
            });
        } catch (QueryException $exception) {
            if ($this->isDuplicateKeyViolation($exception)) {
                return $this->emailConflict();
            }

            Log::error('Customer registration failed due to a database error.', [
                'exception_type' => $exception::class,
            ]);

            return ApiErrorResponse::make(
                'INTERNAL_ERROR',
                'Registration is temporarily unavailable.',
                500,
            );
        }

        if ($result['status'] === 'role_missing') {
            Log::error('Customer registration is unavailable because the Customer role is missing.');

            return ApiErrorResponse::make(
                'INTERNAL_ERROR',
                'Registration is temporarily unavailable.',
                503,
            );
        }

        if ($result['status'] === 'email_exists') {
            return $this->emailConflict();
        }

        /** @var User $user */
        $user = $result['user'];
        $user->load('roles');

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return (new CustomerProfileResource($user))
            ->additional(['message' => 'Registration successful.'])
            ->response()
            ->setStatusCode(201);
    }

    private function emailConflict(): JsonResponse
    {
        return ApiErrorResponse::make(
            'CONFLICT',
            'An account with this email already exists.',
            409,
        );
    }

    private function isDuplicateKeyViolation(QueryException $exception): bool
    {
        return isset($exception->errorInfo[1])
            && (int) $exception->errorInfo[1] === 1062;
    }
}
