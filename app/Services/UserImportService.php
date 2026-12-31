<?php

namespace App\Services;

use App\Contracts\Repositories\DesignationRepositoryInterface;
use App\Contracts\Repositories\RoleRepositoryInterface;
use App\Contracts\Repositories\UserRepositoryInterface;
use App\Enums\UserPermission;
use App\Enums\UserRole;
use App\Models\User;
use App\Rules\Username;
use App\Support\UserWorkbookReader;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class UserImportService
{
    private const ROLES = [
        'dgm/cmc' => UserRole::DeputyGeneralManager->value,
        'line manager' => UserRole::AssistantManager->value,
        'station controller' => 'station_controller',
        'station manager' => UserRole::StationManager->value,
    ];

    public function __construct(
        private UserWorkbookReader $reader,
        private UserRepositoryInterface $repository,
        private RoleRepositoryInterface $roles,
        private DesignationRepositoryInterface $designations,
        private UserService $users,
        private DesignationService $designationService,
    ) {}

    /** @return array{created: int, skipped: int, designations_created: int} */
    public function import(string $path, ?User $actor, bool $dryRun = false): array
    {
        if (! $actor || ! $actor->is_enabled
            || ! $actor->can(UserPermission::CreateUsers->value)
            || ! $actor->can(UserPermission::ManageRoles->value)) {
            $this->fail('Specify an enabled --actor user with user creation and role management permissions.');
        }

        $rows = $this->reader->read($path);
        $availableRoles = $this->roles->managedRoles()->keyBy('name');
        $existingUsers = $this->repository->importIdentifiers();
        $employees = array_fill_keys($existingUsers->pluck('employee_number')->filter(fn (?string $number): bool => $number !== null && $number !== '')->all(), true);
        $names = array_fill_keys($existingUsers->pluck('name')->map(fn (string $name): string => mb_strtolower($name))->all(), true);
        $designations = $this->designations->all();
        $seen = [];
        $prepared = [];
        $newDesignations = [];
        $plannedCodes = [];
        $skipped = 0;

        foreach ($rows as $row) {
            $number = $row['number'];
            [$name, $sourceRole, $employee, $sourceDesignation] = $row['values'];
            $name = $this->clean(str_replace('*', '', $name));
            $sourceDesignation = $this->clean($sourceDesignation);
            $validator = Validator::make([
                'name' => $name, 'employee_number' => $employee, 'designation' => $sourceDesignation,
            ], [
                'name' => ['required', 'string', 'max:255', new Username],
                // Keep the requested password within bcrypt's 72-byte input limit.
                'employee_number' => ['required', 'string', 'max:67', 'regex:/\A[0-9]+\z/'],
                'designation' => ['required', 'string', 'max:30'],
            ]);
            if ($validator->fails()) {
                $this->fail("Row {$number}: ".$validator->errors()->first());
            }

            if (isset($seen[$employee])) {
                $this->fail("Row {$number}: duplicate employee number in the workbook.");
            }
            $seen[$employee] = true;

            $role = self::ROLES[mb_strtolower($this->clean($sourceRole))] ?? null;
            if ($role === null) {
                $this->fail("Row {$number}: unmapped role. Use DGM/CMC, Line Manager, Station Controller or Station Manager.");
            }
            if (! isset($availableRoles[$role])) {
                $this->fail("Row {$number}: required web role {$role} does not exist. Configure this role before importing.");
            }

            if (isset($employees[$employee])) {
                $skipped++;

                continue;
            }

            $username = $name.' '.$employee;
            if (mb_strlen($username) > 255) {
                $this->fail("Row {$number}: username including employee number exceeds 255 characters.");
            }
            $nameKey = mb_strtolower($username);
            if (isset($names[$nameKey])) {
                $this->fail("Row {$number}: username already exists for another employee number.");
            }
            $names[$nameKey] = true;

            $code = $this->designationCode($sourceDesignation);
            $matches = $designations->filter(fn ($designation): bool => $this->designationKey($designation->code) === $this->designationKey($code)
                || $this->designationKey($designation->name) === $this->designationKey($code));
            $exact = $matches->first(fn ($designation): bool => mb_strtolower($designation->code) === mb_strtolower($code));
            if ($exact === null && $matches->count() > 1) {
                $this->fail("Row {$number}: ambiguous designation; resolve duplicate master designations before importing.");
            }
            $designation = $exact ?? $matches->first();
            if ($designation !== null) {
                if (! $designation->is_active) {
                    $this->fail("Row {$number}: inactive designation {$designation->code}. Activate it separately before importing.");
                }
                $code = $designation->code;
            } else {
                $key = $this->designationKey($code);
                $code = $plannedCodes[$key] ??= $code;
                $newDesignations[$code] = ['code' => $code, 'name' => $code, 'is_active' => true];
            }

            $prepared[] = [
                'name' => $username, 'employee_number' => $employee, 'role' => $role,
                'designation' => $code, 'email' => null, 'station_id' => null, 'is_enabled' => true,
            ];
        }

        if (! $dryRun) {
            DB::transaction(function () use ($newDesignations, $prepared, $actor): void {
                foreach ($newDesignations as $attributes) {
                    $this->designationService->create($attributes, $actor);
                }
                foreach ($prepared as $attributes) {
                    $this->users->create([...$attributes, 'password' => 'Dmrc@'.$attributes['employee_number']], $actor);
                }
            });
        }

        return ['created' => count($prepared), 'skipped' => $skipped, 'designations_created' => count($newDesignations)];
    }

    private function designationCode(string $value): string
    {
        return match ($this->designationKey($value)) {
            'mgr' => 'MGR',
            'srcra' => 'Sr. CRA',
            'hdcra' => 'Hd. CRA',
            'srhdcra' => 'Sr. Hd. CRA',
            'srscto' => 'Sr. SC/TO',
            default => $value,
        };
    }

    private function designationKey(string $value): string
    {
        $key = preg_replace('/[\s.\/]+/u', '', mb_strtolower($value));

        return match ($key) {
            'manager' => 'mgr',
            'headcra' => 'hdcra',
            'srheadcra' => 'srhdcra',
            default => $key,
        };
    }

    private function clean(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value));
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
