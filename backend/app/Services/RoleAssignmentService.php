<?php

namespace App\Services;

use App\Models\Role;
use App\Models\User;
use App\Support\RoleSetRules;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

final class RoleAssignmentService
{
    private const TRANSACTION_ATTEMPTS = 3;

    public function __construct(
        private readonly RoleSetRules $roleSetRules,
    ) {}

    /**
     * @return array{id: int|string, roles: list<string>}
     */
    public function replaceRoles(User $actor, User $target, array $proposedRoleNames): array
    {
        if (! $this->roleSetRules->isValidRoleSet($proposedRoleNames)) {
            throw new InvalidArgumentException('The proposed role set is invalid.');
        }

        $actorId = $actor->getKey();
        $targetId = $target->getKey();

        if ($actorId === null || $targetId === null) {
            throw new InvalidArgumentException('Actor and target must be persisted users.');
        }

        return DB::transaction(function () use ($actorId, $targetId, $proposedRoleNames): array {
            $adminRole = Role::query()
                ->where('role_name', 'Admin')
                ->lockForUpdate()
                ->first();

            if ($adminRole === null) {
                throw new LogicException('The canonical Admin role is missing.');
            }

            // This must remain the first consistent read in the transaction.
            $currentAdminUserIds = DB::table('user_role')
                ->where('role_id', $adminRole->getKey())
                ->orderBy('user_id')
                ->pluck('user_id')
                ->all();

            $userIds = array_values(array_unique(
                array_merge($currentAdminUserIds, [$actorId, $targetId]),
                SORT_REGULAR,
            ));
            sort($userIds, SORT_NUMERIC);

            $lockedUsers = User::query()
                ->whereKey($userIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy(fn (User $user): string => (string) $user->getKey());

            $missingUserIds = array_values(array_filter(
                [$actorId, $targetId],
                fn (int|string $userId): bool => ! $lockedUsers->has((string) $userId),
            ));

            if ($missingUserIds !== []) {
                throw $this->userNotFound($missingUserIds[0]);
            }

            if ($lockedUsers->count() !== count($userIds)) {
                throw new LogicException('A role assignment references a missing user.');
            }

            $roleNamesByUserId = $this->lockRoleNamesForUsers($userIds);
            $actorRoleNames = $roleNamesByUserId[(string) $actorId];
            $targetRoleNames = $roleNamesByUserId[(string) $targetId];
            $isSelfAssignment = (string) $actorId === (string) $targetId;

            if ($isSelfAssignment && ! $this->roleSetRules->isValidRoleSet($targetRoleNames)) {
                throw new AuthorizationException('Legacy role correction must target another user.');
            }

            $effectiveActorRoles = $this->roleSetRules->effectiveRoleNames($actorRoleNames);

            if (! in_array('Admin', $effectiveActorRoles, true)) {
                throw new AuthorizationException('A valid Admin role is required.');
            }

            if ($isSelfAssignment && ! in_array('Admin', $proposedRoleNames, true)) {
                throw new AuthorizationException('An Admin cannot remove their own Admin role.');
            }

            $orderedRoleNames = $this->roleSetRules->orderedRoleNames($proposedRoleNames);
            $roleIdsByName = Role::query()
                ->whereIn('role_name', $orderedRoleNames)
                ->pluck('id', 'role_name');

            if ($roleIdsByName->count() !== count($orderedRoleNames)) {
                throw new LogicException('A canonical role record is missing.');
            }

            $roleIds = array_map(
                fn (string $roleName): int|string => $roleIdsByName->get($roleName),
                $orderedRoleNames,
            );

            $lockedUsers->get((string) $targetId)->roles()->sync($roleIds);

            $updatedRoleNamesByUserId = $this->lockRoleNamesForUsers($userIds);
            $effectiveAdminCount = 0;

            foreach ($userIds as $userId) {
                $effectiveRoles = $this->roleSetRules->effectiveRoleNames(
                    $updatedRoleNamesByUserId[(string) $userId],
                );

                if (in_array('Admin', $effectiveRoles, true)) {
                    $effectiveAdminCount++;
                }
            }

            if ($effectiveAdminCount === 0) {
                throw new DomainException('Role replacement would leave no effective Admin users.');
            }

            return [
                'id' => $targetId,
                'roles' => $orderedRoleNames,
            ];
        }, self::TRANSACTION_ATTEMPTS);
    }

    /**
     * @param  list<int|string>  $userIds
     * @return array<string, list<mixed>>
     */
    private function lockRoleNamesForUsers(array $userIds): array
    {
        $assignments = DB::table('user_role')
            ->whereIn('user_id', $userIds)
            ->orderBy('user_id')
            ->orderBy('role_id')
            ->lockForUpdate()
            ->get(['user_id', 'role_id']);

        $roleNamesById = Role::query()
            ->whereIn('id', $assignments->pluck('role_id')->unique()->all())
            ->pluck('role_name', 'id');

        $roleNamesByUserId = [];

        foreach ($userIds as $userId) {
            $roleNamesByUserId[(string) $userId] = [];
        }

        foreach ($assignments as $assignment) {
            $roleNamesByUserId[(string) $assignment->user_id][] = $roleNamesById->get(
                $assignment->role_id,
            );
        }

        return $roleNamesByUserId;
    }

    private function userNotFound(int|string $userId): ModelNotFoundException
    {
        $exception = new ModelNotFoundException;
        $exception->setModel(User::class, [$userId]);

        return $exception;
    }
}
