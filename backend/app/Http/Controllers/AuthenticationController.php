<?php

namespace App\Http\Controllers;

use App\Http\Resources\CustomerProfileResource;
use App\Http\Responses\ApiErrorResponse;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthenticationController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $this->rejectUnknownRequestFields($request, ['email', 'password']);

        $credentials = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::guard('web')->attempt($credentials)) {
            return ApiErrorResponse::make(
                'UNAUTHENTICATED',
                'Invalid email or password.',
                401,
            );
        }

        $request->session()->regenerate();

        /** @var User $user */
        $user = Auth::guard('web')->user();
        $user->unsetRelation('roles')->load('roles');

        return (new CustomerProfileResource($user))
            ->additional(['message' => 'Login successful.'])
            ->response();
    }

    public function me(Request $request): CustomerProfileResource
    {
        /** @var User $user */
        $user = $request->user();
        $user->unsetRelation('roles')->load('roles');

        return new CustomerProfileResource($user);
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
