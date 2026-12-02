<?php

use App\Enums\UserPermission;
use App\Enums\UserRole;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recall_letters', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contractor_id')->constrained()->restrictOnDelete();
            $table->string('contract_group', 26);
            $table->unsignedInteger('sequence');
            $table->string('letter_number');
            $table->date('letter_date');
            $table->string('agency_name');
            $table->text('agency_address')->nullable();
            $table->string('contract_number', 100);
            $table->longText('employees');
            $table->text('copy_to')->nullable();
            $table->timestamps();
            $table->unique(['contractor_id', 'contract_group', 'sequence'], 'recall_letter_sequence_unique');
            $table->unique(['contractor_id', 'letter_number']);
        });
        Schema::create('recall_letter_memos', function (Blueprint $table): void {
            $table->foreignId('memo_id')->primary()->constrained('service_deficiency_memos')->restrictOnDelete();
            $table->foreignId('recall_letter_id')->constrained()->cascadeOnDelete();
        });

        $permission = Permission::findOrCreate(UserPermission::ManageRecallLetters->value, 'web');
        Role::query()->where('guard_name', 'web')->whereIn('name', [UserRole::Administrator->value, UserRole::ManagerOperations->value])
            ->each(fn (Role $role) => $role->givePermissionTo($permission));
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()->where('guard_name', 'web')->where('name', UserPermission::ManageRecallLetters->value)->first()?->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Schema::dropIfExists('recall_letter_memos');
        Schema::dropIfExists('recall_letters');
    }
};
