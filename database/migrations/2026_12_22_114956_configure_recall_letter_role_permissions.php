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
            $view = Permission::findOrCreate(UserPermission::ViewRecallLetters->value, 'web');
            $manage = Permission::findOrCreate(UserPermission::ManageRecallLetters->value, 'web');
            foreach ([UserRole::Administrator, UserRole::CmcStaff, ...UserRole::cmcReviewers()] as $name) {
                $role = Role::findOrCreate($name->value, 'web');
                $before = $role->permissions()->pluck('name')->all();
                $role->givePermissionTo($view);
                if (in_array($name, UserRole::cmcReviewers(), true)) {
                    $role->revokePermissionTo($manage);
                } else {
                    $role->givePermissionTo($manage);
                }
                $after = $role->permissions()->pluck('name')->all();
                if (DB::table('users')->exists() && (array_diff($after, $before) !== [] || array_diff($before, $after) !== [])) {
                    app(AuditService::class)->record($role, null, 'role.recall_letters.configured',
                        ['permissions' => $before], ['permissions' => $after]);
                }
            }
        });
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Preserve read-only reviewer access and audit history; restore permissions with a forward migration.
    }
};
