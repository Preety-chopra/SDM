<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MemoStaffSignatureLinkTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith([UserRole::Administrator])]
    #[TestWith([UserRole::Station])]
    #[TestWith([UserRole::StationManager])]
    #[TestWith([UserRole::AssistantManager])]
    #[TestWith([UserRole::ManagerOperations])]
    #[TestWith([UserRole::CmcTeamLead])]
    #[TestWith([UserRole::CmcStaff])]
    #[TestWith([UserRole::DeputyGeneralManager])]
    #[TestWith([UserRole::Aft])]
    public function test_sdm_details_hide_the_staff_signature_proof_link_even_with_saved_proof(UserRole $role): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $viewer = User::factory()->create();
        $viewer->assignRole($role->value);
        $memo = ServiceDeficiencyMemo::factory()->create(['created_by' => $viewer->id]);
        $memo->workflowSteps()->create([
            'round' => 1,
            'sequence' => 1,
            'stage' => WorkflowStepType::StationManager->value,
            'role' => UserRole::StationManager->value,
            'assigned_to' => $viewer->id,
            'assigned_name' => $viewer->name,
            'decision' => 'pending',
        ]);
        $memo->staffAcknowledgement()->create([
            'mobile_number' => '9999999999',
            'original_name' => 'signature.png',
            'proof_path' => 'staff-signatures/signature.png',
            'mime_type' => 'image/png',
            'acknowledged_at' => now(),
        ]);

        $this->actingAs($viewer)->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertDontSee('View private staff signature proof')
            ->assertDontSee(route('sdm-memos.staff-signature.download', $memo), false);
    }
}
