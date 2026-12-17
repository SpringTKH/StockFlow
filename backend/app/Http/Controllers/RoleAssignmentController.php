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
        string $userId,
        RoleAssignmentService $roleAssignmentService,
    ): JsonResponse {
        $actor = $request->user();

        if (! $actor instanceof User) {
            throw new AuthenticationException;
        }

        $target = User::query()->findOrFail($userId);

        /** @var array{id: int|string, roles: list<string>} $result */
        $result = $roleAssignmentService->replaceRoles(
            $actor,
            $target,
            $request->validated()['roles'],
        );

        return response()->json($result, 200);
    }
}
