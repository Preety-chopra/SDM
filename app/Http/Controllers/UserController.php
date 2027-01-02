<?php

namespace App\Http\Controllers;

use App\Contracts\Repositories\StationRepositoryInterface;
use App\Enums\UserRole;
use App\Http\Requests\BulkDisableUsersRequest;
use App\Http\Requests\ListUsersRequest;
use App\Http\Requests\StoreUserRequest;
use App\Http\Requests\UpdateUserRequest;
use App\Http\Requests\UpdateUserStatusRequest;
use App\Models\User;
use App\Services\DesignationService;
use App\Services\RoleService;
use App\Services\UserService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    public function __construct(
        private UserService $users,
        private RoleService $roles,
        private StationRepositoryInterface $stations,
        private DesignationService $designations,
    ) {}

    public function index(ListUsersRequest $request, ?string $role = null): View
    {
        $userRole = $role === null ? null : $this->roles->findManagedByNameOrFail($role);

        return view('users.index', [
            'role' => $userRole,
            'users' => $this->users->paginate(
                $userRole?->name,
                $request->string('search')->trim()->toString() ?: null,
                $request->validated('status'),
            ),
        ]);
    }

    public function create(string $role): View
    {
        Gate::authorize('create', User::class);
        $roles = $this->roles->managedRoles();

        return $this->createView(
            $this->roles->findManagedByNameOrFail($role),
            $roles,
            false,
        );
    }

    public function createAny(): View
    {
        Gate::authorize('create', User::class);
        $roles = $this->roles->managedRoles()
            ->reject(fn (Role $role): bool => $role->name === UserRole::Station->value)
            ->values();
        $selectedRole = $roles->first();

        abort_if($selectedRole === null, 404, 'Create a role before creating a user.');

        return $this->createView($selectedRole, $roles, true);
    }

    /** @param Collection<int, Role> $roles */
    private function createView(Role $selectedRole, Collection $roles, bool $generalCreate): View
    {
        $stations = $this->stations->activeWithLines();

        return view('users.create', [
            'selectedRole' => $selectedRole,
            'roles' => $roles,
            'stations' => $stations,
            'lines' => $stations->pluck('metroLine')->filter()->unique('id')->sortBy('code', SORT_NATURAL | SORT_FLAG_CASE)->values(),
            'directStationRoleNames' => $this->roles->directStationRoleNames($roles),
            'designations' => $this->designations->active(),
            'generalCreate' => $generalCreate,
        ]);
    }

    public function store(StoreUserRequest $request): RedirectResponse
    {
        $user = $this->users->create($request->validated(), $request->user());
        $role = $request->validated('role');

        return redirect()->route('users.index', $role)
            ->with('status', "{$user->name} was created successfully.");
    }

    public function edit(User $user): View
    {
        Gate::authorize('update', $user);
        $user->loadMissing(['roles', 'station.metroLine']);
        $stations = $this->stations->activeWithLines();
        $roles = $this->roles->managedRoles();

        return view('users.edit', [
            'managedUser' => $user,
            'selectedRole' => $this->roles->findManagedByNameOrFail($user->roles->sole()->name),
            'roles' => $roles,
            'stations' => $stations,
            'lines' => $stations->pluck('metroLine')->filter()->unique('id')->sortBy('code', SORT_NATURAL | SORT_FLAG_CASE)->values(),
            'directStationRoleNames' => $this->roles->directStationRoleNames($roles),
            'designations' => $this->designations->active(),
        ]);
    }

    public function update(UpdateUserRequest $request, User $user): RedirectResponse
    {
        $updatedUser = $this->users->update($user, $request->validated(), $request->user());
        $role = $request->validated('role');

        return redirect()->route('users.index', $role)
            ->with('status', "{$updatedUser->name} was updated successfully.");
    }

    public function status(UpdateUserStatusRequest $request, User $user): RedirectResponse
    {
        $updatedUser = $this->users->setEnabled($user, $request->boolean('is_enabled'), $request->user());
        $state = $updatedUser->is_enabled ? 'enabled' : 'disabled';

        return back()->with('status', "{$updatedUser->name} was {$state}.");
    }

    public function bulkDisable(BulkDisableUsersRequest $request, ?string $role = null): RedirectResponse
    {
        $userRole = $role === null ? null : $this->roles->findManagedByNameOrFail($role);
        $count = $this->users->bulkDisable(
            $userRole?->name,
            $request->validated('user_ids'),
            $request->string('search')->trim()->toString() ?: null,
            $request->validated('status'),
            $request->user(),
        );

        return back()->with('status', trans_choice(':count user was disabled.|:count users were disabled.', $count));
    }
}
