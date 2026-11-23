<?php

namespace App\Http\Controllers;

use App\Http\Requests\ReplaceUserRolesRequest;
use App\Models\User;
use App\Services\RoleAssignmentService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;

class RoleAssignmentController extends Controller
{
    public function __invoke(
        ReplaceUserRolesRequest $request,
        User $userId,
        RoleAssignmentService $roleAssignmentService,
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            throw new AuthenticationException;
        }

        /** @var array{id: int|string, roles: list<string>} $result */
        $result = $roleAssignmentService->replaceRoles(
            $actor,
            $userId,
            $request->validated()['roles'],
        );

        return response()->json($result, 200);
    }
}
