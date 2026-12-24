<?php

namespace App\Services;

use App\Exceptions\FirstAdminAlreadyExistsException;
use App\Models\Role;
use App\Models\User;
use App\Support\RoleSetRules;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use LogicException;

final class FirstAdminProvisioningService
{
    public const MIN_PASSWORD_BYTES = 12;

    public const MAX_PASSWORD_BYTES = 72;

    private const TRANSACTION_ATTEMPTS = 3;

    public function __construct(
        private readonly RoleSetRules $roleSetRules,
    ) {}

    /**
     * Provision the single initial Admin user under the Admin Role Row Mutex:
     * `roles(Admin) [FOR UPDATE]` -> `users (ASC) [FOR UPDATE]` -> `user_role (ASC) [FOR UPDATE]`.
     *
     * Refuses with {@see FirstAdminAlreadyExistsException} whenever any effective Admin already exists.
     */
    public function provision(string $name, string $email, string $password): User
    {
        $normalizedName = trim($name);
        $normalizedEmail = trim($email);

        $validator = Validator::make(
            [
                'name' => $normalizedName,
                'email' => $normalizedEmail,
            ],
            [
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'string', 'email', 'max:255'],
            ],
        );

        if ($validator->fails()) {
            throw new InvalidArgumentException((string) $validator->errors()->first());
        }

        $passwordByteLength = strlen($password);
        if ($passwordByteLength < self::MIN_PASSWORD_BYTES || $passwordByteLength > self::MAX_PASSWORD_BYTES) {
            throw new InvalidArgumentException(
                sprintf(
                    'Password must be between %d and %d bytes.',
                    self::MIN_PASSWORD_BYTES,
                    self::MAX_PASSWORD_BYTES,
                ),
            );
        }

        try {
            return DB::transaction(function () use ($normalizedName, $normalizedEmail, $password): User {
                // 1. Admin Role Row Mutex: lock canonical Admin row in `roles` first.
                $adminRole = Role::query()
                    ->where('role_name', 'Admin')
                    ->lockForUpdate()
                    ->first();

                if ($adminRole === null) {
                    throw new LogicException('The canonical Admin role is missing.');
                }

                // 2. Discover candidate users holding the Admin role (ordered by user_id ASC).
                $candidateUserIds = DB::table('user_role')
                    ->where('role_id', $adminRole->getKey())
                    ->orderBy('user_id')
                    ->pluck('user_id')
                    ->all();

                if ($candidateUserIds !== []) {
                    sort($candidateUserIds, SORT_NUMERIC);

                    // 3. Lock candidate users in ascending ID order.
                    User::query()
                        ->whereKey($candidateUserIds)
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get();

                    // 4. Lock their user_role rows in ascending (user_id, role_id) order.
                    $assignments = DB::table('user_role')
                        ->whereIn('user_id', $candidateUserIds)
                        ->orderBy('user_id')
                        ->orderBy('role_id')
                        ->lockForUpdate()
                        ->get(['user_id', 'role_id']);

                    $roleNamesById = Role::query()
                        ->whereIn('id', $assignments->pluck('role_id')->unique()->all())
                        ->pluck('role_name', 'id');

                    $roleNamesByUserId = [];
                    foreach ($candidateUserIds as $uid) {
                        $roleNamesByUserId[(string) $uid] = [];
                    }

                    foreach ($assignments as $assignment) {
                        $roleNamesByUserId[(string) $assignment->user_id][] = $roleNamesById->get(
                            $assignment->role_id,
                        );
                    }

                    foreach ($roleNamesByUserId as $assignedRoleNames) {
                        $effectiveRoles = $this->roleSetRules->effectiveRoleNames($assignedRoleNames);
                        if (in_array('Admin', $effectiveRoles, true)) {
                            throw new FirstAdminAlreadyExistsException(
                                'Refusing to create first Admin because a valid Admin account already exists.',
                            );
                        }
                    }
                }

                if (User::query()->where('email', $normalizedEmail)->exists()) {
                    throw new InvalidArgumentException('An account with this email address already exists.');
                }

                $user = new User;
                $user->name = $normalizedName;
                $user->email = $normalizedEmail;
                $user->password = $password;
                $user->account_country = null;
                $user->save();

                $user->roles()->attach($adminRole->getKey());

                return $user;
            }, self::TRANSACTION_ATTEMPTS);
        } catch (QueryException $exception) {
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw new InvalidArgumentException(
                    'An account with this email address already exists.',
                    previous: $exception,
                );
            }

            throw $exception;
        }
    }
}
