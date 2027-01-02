<?php

namespace App\Services;

use App\Contracts\Repositories\UserRepositoryInterface;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UserService
{
    public function __construct(
        private UserRepositoryInterface $users,
        private StationHierarchyService $hierarchies,
        private RoleService $roles,
        private AuditService $audit,
    ) {}

    public function paginate(?string $role, ?string $search, ?string $status): LengthAwarePaginator
    {
        $enabled = match ($status) {
            'enabled' => true,
            'disabled' => false,
            default => null,
        };

        return $this->users->paginateByRole($role, $search, $enabled);
    }

    /** @return array<string, array{total: int, enabled: int, disabled: int}> */
    public function managedRoleCounts(array $roles): array
    {
        return $this->users->managedRoleCounts($roles);
    }

    public function enabledForRole(UserRole $role): Collection
    {
        return $this->users->enabledForRole($role->value);
    }

    /** @param array<string, mixed> $data */
    public function create(array $data, ?User $actor = null): User
    {
        return DB::transaction(function () use ($data, $actor): User {
            $roleName = $data['role'];
            $role = UserRole::tryFrom($roleName);
            $attributes = $this->attributesForRole($data, $role, $roleName);
            $attributes['email_verified_at'] = now();

            $user = $this->users->create($attributes);
            $user->syncRoles([$roleName]);
            $this->audit->record($user, $actor, 'user.created', after: $this->auditValues($user));

            return $user;
        });
    }

    /** @param array<string, mixed> $data */
    public function update(User $user, array $data, ?User $actor = null): User
    {
        return DB::transaction(function () use ($user, $data, $actor): User {
            $before = $this->auditValues($user);
            if ($user->roles()->value('name') !== $data['role']) {
                $this->hierarchies->ensureUserCanBeChanged($user);
            }
            $roleName = $data['role'];
            $role = UserRole::tryFrom($roleName);
            $attributes = $this->attributesForRole($data, $role, $roleName);

            if (blank($attributes['password'] ?? null)) {
                unset($attributes['password']);
            }

            $user = $this->users->update($user, $attributes);
            $user->syncRoles([$roleName]);
            $this->audit->record($user, $actor, 'user.updated', $before, [
                ...$this->auditValues($user->unsetRelation('roles')),
                'password_changed' => filled($data['password'] ?? null),
            ]);

            return $user;
        });
    }

    public function changePassword(User $user, string $password): User
    {
        return DB::transaction(function () use ($user, $password): User {
            $user = $this->users->update($user, ['password' => $password]);
            $this->audit->record($user, $user, 'user.password_changed', after: ['password_changed' => true]);

            return $user;
        });
    }

    public function setEnabled(User $user, bool $enabled, ?User $actor = null): User
    {
        return DB::transaction(function () use ($user, $enabled, $actor): User {
            if (! $enabled) {
                $this->hierarchies->ensureUserCanBeChanged($user);
            }

            return $this->persistStatusChange($user, $enabled, $actor);
        });
    }

    /** @param list<int>|null $userIds */
    public function bulkDisable(?string $role, ?array $userIds, ?string $search, ?string $status, User $actor): int
    {
        return DB::transaction(function () use ($role, $userIds, $search, $status, $actor): int {
            $users = $this->users->bulkDisableCandidates(
                $role,
                $userIds,
                $userIds === null ? $search : null,
                $userIds === null ? $status !== 'disabled' : null,
            );

            if ($userIds !== null && $users->count() !== count($userIds)) {
                throw ValidationException::withMessages(['user_ids' => 'One or more selected users cannot be managed in this list.']);
            }

            $enabledUsers = $users->filter(fn (User $user): bool => $user->is_enabled);
            $this->hierarchies->ensureUsersCanBeChanged($enabledUsers->pluck('id')->all());

            foreach ($enabledUsers as $user) {
                $this->persistStatusChange($user, false, $actor);
            }

            return $enabledUsers->count();
        });
    }

    private function persistStatusChange(User $user, bool $enabled, ?User $actor): User
    {
        $before = ['is_enabled' => $user->is_enabled];
        $user = $this->users->setEnabled($user, $enabled);
        $this->audit->record($user, $actor, $enabled ? 'user.enabled' : 'user.disabled', $before, ['is_enabled' => $enabled]);

        return $user;
    }

    private function auditValues(User $user): array
    {
        return [
            ...$user->only(['name', 'employee_number', 'designation', 'station_id', 'is_enabled']),
            'roles' => $user->getRoleNames()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributesForRole(array $data, ?UserRole $role, string $roleName): array
    {
        $attributes = Arr::except($data, ['role', 'line_id', 'password_confirmation']);

        if (! $this->roles->requiresDirectStationAssignment($roleName)) {
            $attributes['station_id'] = null;
        }

        if ($role === UserRole::Station) {
            $attributes['employee_number'] = $attributes['employee_number'] ?: null;
        }

        return $attributes;
    }
}
