<?php

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\UserRepositoryInterface;
use App\Enums\UserRole;
use App\Models\User;
use App\Support\TablePagination;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class UserRepository implements UserRepositoryInterface
{
    public function __construct(private TablePagination $pagination) {}

    public function findByLoginIdentifier(string $identifier): ?User
    {
        return User::query()->where('name', $identifier)->first()
            ?? User::query()->where('employee_number', $identifier)->first();
    }

    public function importIdentifiers(): Collection
    {
        return User::query()->get(['name', 'employee_number']);
    }

    public function paginateByRole(?string $role, ?string $search, ?bool $enabled): LengthAwarePaginator
    {
        return $this->managedUsers($role, $search, $enabled)
            ->select(['id', 'name', 'email', 'employee_number', 'phone', 'designation', 'station_id', 'is_enabled', 'created_at'])
            ->with(['station:id,line_id,code,name', 'station.metroLine:id,code,name', 'roles'])
            ->latest()
            ->orderByDesc('id')
            ->paginate($this->pagination->perPage)
            ->withQueryString();
    }

    public function bulkDisableCandidates(?string $role, ?array $userIds, ?string $search, ?bool $enabled): Collection
    {
        return $this->managedUsers($role, $search, $enabled)
            ->when($userIds !== null, fn (Builder $query) => $query->whereKey($userIds))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    private function managedUsers(?string $role, ?string $search, ?bool $enabled): Builder
    {
        return User::query()
            ->withoutRole(UserRole::Administrator->value)
            ->when($role !== null, fn (Builder $query) => $query->role($role))
            ->when($search, function (Builder $query, string $search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('employee_number', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                });
            })
            ->when($enabled !== null, fn (Builder $query) => $query->where('is_enabled', $enabled));
    }

    public function managedRoleCounts(array $roles): array
    {
        $counts = [];

        foreach ($roles as $role) {
            $query = User::query()->role($role);
            $total = (clone $query)->count();
            $enabled = (clone $query)->where('is_enabled', true)->count();

            $counts[$role] = [
                'total' => $total,
                'enabled' => $enabled,
                'disabled' => $total - $enabled,
            ];
        }

        return $counts;
    }

    public function enabledForRole(string $role): Collection
    {
        return User::query()
            ->select(['id', 'name', 'employee_number'])
            ->role($role)
            ->where('is_enabled', true)
            ->orderBy('name')
            ->get();
    }

    public function findEnabledForRoleByEmployeeNumber(string $role, string $employeeNumber): ?User
    {
        return User::query()
            ->role($role)
            ->where('employee_number', $employeeNumber)
            ->where('is_enabled', true)
            ->first();
    }

    public function create(array $attributes): User
    {
        return User::query()->create($attributes);
    }

    public function update(User $user, array $attributes): User
    {
        $user->update($attributes);

        return $user->refresh();
    }

    public function setEnabled(User $user, bool $enabled): User
    {
        $user->update(['is_enabled' => $enabled]);

        return $user->refresh();
    }

    public function acknowledgeFeedback(User $user, int $feedbackId): bool
    {
        return User::query()->whereKey($user->id)
            ->where('feedback_last_seen_id', '<', $feedbackId)
            ->update(['feedback_last_seen_id' => $feedbackId]) > 0;
    }
}
