<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateAccountCountryRequest;
use App\Http\Resources\CustomerProfileResource;
use App\Http\Resources\SavedAddressResource;
use App\Http\Responses\ApiErrorResponse;
use App\Models\User;
use App\Services\AccountCountryService;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class AuthenticationController extends Controller
{
    private const LOGIN_MAX_ATTEMPTS_PER_ACCOUNT_IP = 5;

    private const LOGIN_DECAY_SECONDS = 60;

    public function login(Request $request): JsonResponse
    {
        $this->rejectUnknownRequestFields($request, ['email', 'password']);

        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string'],
        ]);

        $accountIpKey = $this->loginThrottleKey($credentials['email'], (string) $request->ip());

        if (RateLimiter::tooManyAttempts($accountIpKey, self::LOGIN_MAX_ATTEMPTS_PER_ACCOUNT_IP)) {
            $retryAfter = max(1, RateLimiter::availableIn($accountIpKey));

            throw new ThrottleRequestsException('Too Many Attempts.', null, [
                'Retry-After' => $retryAfter,
                'X-RateLimit-Limit' => self::LOGIN_MAX_ATTEMPTS_PER_ACCOUNT_IP,
                'X-RateLimit-Remaining' => 0,
            ]);
        }

        if (! Auth::guard('web')->attempt($credentials)) {
            RateLimiter::hit($accountIpKey, self::LOGIN_DECAY_SECONDS);

            return ApiErrorResponse::make(
                'UNAUTHENTICATED',
                'Invalid email or password.',
                401,
            );
        }

        RateLimiter::clear($accountIpKey);
        $request->session()->regenerate();

        /** @var User $user */
        $user = Auth::guard('web')->user();
        $user->unsetRelation('roles')->load('roles');

        return (new CustomerProfileResource($user))
            ->additional(['message' => 'Login successful.'])
            ->response();
    }

    private function loginThrottleKey(string $email, string $ip): string
    {
        return 'login-attempt:'.Str::lower(Str::trim($email)).'|'.$ip;
    }

    public function me(Request $request): CustomerProfileResource
    {
        /** @var User $user */
        $user = $request->user();
        $user->unsetRelation('roles')->load('roles');

        return new CustomerProfileResource($user);
    }

    public function updateAccountCountry(
        UpdateAccountCountryRequest $request,
        AccountCountryService $accountCountryService,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        $result = $accountCountryService->update(
            $user,
            $request->accountCountry(),
            $request->defaultAddressId(),
        );

        return response()->json([
            'data' => array_merge(
                (new CustomerProfileResource($result['user']))->resolve($request),
                [
                    'default_address' => $result['default_address'] !== null
                        ? (new SavedAddressResource($result['default_address']))->resolve($request)
                        : null,
                    'cart_cleared' => $result['cart_cleared'],
                ],
            ),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json([
            'message' => 'Logout successful.',
        ]);
    }
}
