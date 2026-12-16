<?php

use App\Enums\UserPermission;
use App\Enums\UserRole;
use App\Services\AuditService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        DB::transaction(function (): void {
            $role = Role::findOrCreate(UserRole::CmcStaff->value, 'web');
            $before = $role->permissions()->pluck('name')->all();
            $permissions = [UserPermission::CreateMemos, UserPermission::ViewOwnMemos, UserPermission::UpdateOwnDraftMemos, UserPermission::SubmitOwnDraftMemos];
            $role->givePermissionTo(array_map(fn (UserPermission $permission) => Permission::findOrCreate($permission->value, 'web'), $permissions));
            $after = $role->permissions()->pluck('name')->all();
            if (DB::table('users')->exists() && array_diff($after, $before) !== []) {
                app(AuditService::class)->record($role, null, 'role.cmc_staff.memo_creation_granted',
                    ['permissions' => $before], ['permissions' => $after]);
            }
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Preserve existing role assignments and audit history; revoke access through role administration if needed.
    }
};
