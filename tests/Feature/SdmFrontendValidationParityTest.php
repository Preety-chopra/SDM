<?php

namespace Tests\Feature;

use App\Enums\DeficiencyType;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Http\Requests\BulkCmcMemoActionRequest;
use App\Http\Requests\BulkForwardMemosRequest;
use App\Http\Requests\BulkLineManagerHandoverRequest;
use App\Http\Requests\BulkVerifyMemosRequest;
use App\Http\Requests\StoreAndSubmitMemoRequest;
use App\Http\Requests\StoreMemoAttachmentRequest;
use App\Http\Requests\StoreMemoDeductionRequest;
use App\Http\Requests\StoreMemoObjectionRequest;
use App\Http\Requests\StoreMemoPenaltyLetterRequest;
use App\Http\Requests\StoreMemoRequest;
use App\Http\Requests\StoreMemoWorkflowActionRequest;
use App\Http\Requests\UpdateMemoCmcAssignmentRequest;
use App\Http\Requests\UpdateMemoCmcTeamLeadRequest;
use App\Http\Requests\UpdateMemoLineManagerRequest;
use App\Http\Requests\UpdateMemoStationManagerRequest;
use App\Models\Contractor;
use App\Models\Line;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\SdmFormSnapshot;
use Tests\TestCase;

class SdmFrontendValidationParityTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('workflowStages')]
    public function test_rendered_role_actions_match_the_backend_request_validation(string $stage, string $mode): void
    {
        [$memo, $users, $clauseId] = $this->workflowMemo($stage, $mode);
        $actor = $mode === 'legacy' ? $users[WorkflowStage::from($stage)->role()->value] : $users[WorkflowStepType::from($stage)->role()->value];
        $this->actingAs($actor);
        if ($stage === WorkflowStepType::DgmAftReview->value) {
            // Dy. HOD/AFT intentionally has no SDM page; its report interface is separate.
            $this->get(route('sdm-memos.show', $memo))->assertForbidden();

            return;
        }
        $html = $this->get(route('sdm-memos.show', $memo))->assertOk()->getContent();
        $url = route('sdm-memos.workflow.store', $memo);
        $actions = $this->renderedActions($html, $url);
        $this->assertNotEmpty($actions, 'The assigned reviewer must have an SDM action.');
        $this->registerValidationRoute(StoreMemoWorkflowActionRequest::class);
        $cases = [];
        foreach ($actions as $action) {
            $snapshot = SdmFormSnapshot::capture($html, $url, $action);
            $names = array_unique(array_map(fn (array $field): string => explode('[', $field['name'] ?? '')[0], $snapshot['fields']));
            $payload = array_intersect_key([
                'action' => $action, 'remarks' => 'Reviewed for validation parity.',
                'forward_to_employee_number' => $users[UserRole::AssistantManager->value]->employee_number,
                'cmc_staff_id' => $users[UserRole::CmcStaff->value]->id,
                'items' => [['contract_penalty_clause_id' => $clauseId, 'proposed_amount' => 100]],
                'negative_points' => 0, 'proposed_total' => 100, 'staff_action' => 'warning',
            ], array_flip([...$names, 'action']));
            $variants = ['valid' => $payload];
            foreach (['remarks', 'forward_to_employee_number', 'cmc_staff_id', 'negative_points', 'proposed_total', 'staff_action', 'items'] as $field) {
                if (! array_key_exists($field, $payload)) {
                    continue;
                }
                $without = $payload;
                unset($without[$field]);
                $variants['missing '.$field] = $without;
            }
            if (array_key_exists('remarks', $payload)) {
                $variants['blank remarks'] = [...$payload, 'remarks' => " \n "];
                $variants['maximum remarks'] = [...$payload, 'remarks' => str_repeat('x', 5000)];
                $variants['oversized remarks'] = [...$payload, 'remarks' => str_repeat('x', 5001)];
            }
            if (array_key_exists('forward_to_employee_number', $payload)) {
                $variants['unknown recipient'] = [...$payload, 'forward_to_employee_number' => 'UNKNOWN'];
                $variants['wrong role recipient'] = [...$payload, 'forward_to_employee_number' => $actor->employee_number];
                $variants['blank recipient'] = [...$payload, 'forward_to_employee_number' => '   '];
            }
            foreach (['negative_points', 'proposed_total'] as $field) {
                if (array_key_exists($field, $payload)) {
                    foreach ([-1, '1.5', 'bad'] as $value) {
                        $variants[$field.' '.$value] = [...$payload, $field => $value];
                    }
                }
            }
            foreach ($variants as $name => $data) {
                $response = $this->post('/api/_test/sdm-validation/'.$memo->id, $data, ['Accept' => 'application/json']);
                $this->assertContains($response->status(), [200, 422], $stage.' '.$action.' '.$name.': '.$response->getContent());
                $cases[] = [
                    'name' => $stage.' '.$action.' '.$name, 'snapshot' => $snapshot,
                    'action' => $action, 'payload' => $data, 'backend' => $response->status() === 200,
                    'backend_errors' => $response->json('errors') ?? [],
                ];
            }
        }
        $this->assertFrontendParity($cases);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.workflow.forward']);
    }

    public static function workflowStages(): array
    {
        $cases = [];
        foreach (WorkflowStepType::generalRoute() as $stage) {
            $cases[$stage->value] = [$stage->value, 'general'];
        }
        foreach ([WorkflowStepType::DgmAftReview, WorkflowStepType::DgmCmcToReview, WorkflowStepType::CmcAssignment] as $stage) {
            $cases['AFT '.$stage->value] = [$stage->value, 'aft'];
        }
        $cases['CMC initiated SM review'] = [WorkflowStepType::CmcVerification->value, 'cmc'];
        foreach (WorkflowStage::cases() as $stage) {
            $cases['legacy '.$stage->value] = [$stage->value, 'legacy'];
        }

        return $cases;
    }

    #[DataProvider('bulkActions')]
    public function test_bulk_role_actions_match_backend_rules_and_accept_large_selections(string $stage, string $category, string $route, string $requestClass, string $action, ?int $largeBatchSize): void
    {
        [$memo, $users] = $this->workflowMemo($stage, 'general');
        $actor = $users[WorkflowStepType::from($stage)->role()->value];
        if ($stage === WorkflowStepType::CmcAssignment->value) {
            $memo->update(['cmc_staff_id' => null]);
        }
        $replacement = User::factory()->create(['employee_number' => 'PARITY-OTHER-LINE']);
        $replacement->assignRole(UserRole::AssistantManager->value);
        $html = $this->actingAs($actor)->get(route('sdm-memos.index', ['category' => $category]))->assertOk()->getContent();
        $snapshot = SdmFormSnapshot::capture($html, route($route));
        $checkbox = collect($snapshot['fields'])->firstWhere('name', 'memo_ids[]');
        $this->assertNotNull($checkbox, 'Bulk selection must be associated with its action form.');
        $payload = ['memo_ids' => [$memo->id], 'category' => $category];
        if ($action !== '') {
            $payload['action'] = $action;
        }
        if ($requestClass === BulkCmcMemoActionRequest::class && $action === 'assign') {
            $payload['cmc_staff_id'] = $users[UserRole::CmcStaff->value]->id;
        }
        if ($requestClass === BulkLineManagerHandoverRequest::class) {
            unset($payload['category']);
            $payload['line_manager_employee_number'] = $replacement->employee_number;
        }
        if ($requestClass === BulkForwardMemosRequest::class) {
            $payload['destination'] = WorkflowStepType::AmCmcToScrutiny->value;
        }
        if ($action === 'return') {
            $payload['remarks'] = 'Recheck the selected SDMs.';
        }
        $variants = ['valid' => $payload, 'empty selection' => [...$payload, 'memo_ids' => []]];
        foreach (['remarks', 'cmc_staff_id', 'line_manager_employee_number'] as $field) {
            if (array_key_exists($field, $payload)) {
                $without = $payload;
                unset($without[$field]);
                $variants['missing '.$field] = $without;
                if ($field !== 'cmc_staff_id') {
                    $variants['whitespace '.$field] = [...$payload, $field => '   '];
                }
            }
        }
        if ($largeBatchSize !== null) {
            $ids = ServiceDeficiencyMemo::factory()->count($largeBatchSize)->create(['station_id' => $memo->station_id])->modelKeys();
            $variants['large selection'] = [...$payload, 'memo_ids' => $ids];
            $variants['larger selection'] = [...$payload, 'memo_ids' => [...$ids, $memo->id]];
        }
        $this->registerValidationRoute($requestClass);
        $cases = [];
        foreach ($variants as $name => $data) {
            $response = $this->post('/api/_test/sdm-validation/'.$memo->id, $data, ['Accept' => 'application/json']);
            $this->assertContains($response->status(), [200, 422], $response->getContent());
            $caseSnapshot = $snapshot;
            // Model selected controls across table pages using the actual rendered checkbox attributes.
            $caseSnapshot['fields'] = array_values(array_filter($snapshot['fields'], fn (array $field): bool => ($field['name'] ?? '') !== 'memo_ids[]'));
            foreach ($data['memo_ids'] as $id) {
                $caseSnapshot['fields'][] = [...$checkbox, 'value' => (string) $id];
            }
            $cases[] = ['name' => $route.' '.$action.' '.$name, 'snapshot' => $caseSnapshot,
                'payload' => $data, 'action' => $action, 'backend' => $response->status() === 200,
                'backend_errors' => $response->json('errors') ?? []];
        }
        $this->assertFrontendParity($cases);
    }

    public static function bulkActions(): array
    {
        return [
            'AM Line handover' => ['line_penalty_review', 'pending', 'sdm-memos.bulk-line-manager-handover', BulkLineManagerHandoverRequest::class, '', 30],
            'CMC Staff verify' => ['cmc_assessment', 'pending', 'sdm-memos.bulk-verify.store', BulkVerifyMemosRequest::class, '', 15],
            'AM CMC received forwarding' => ['am_cmc_to_scrutiny', 'received_from_lines', 'sdm-memos.bulk-forward', BulkForwardMemosRequest::class, '', null],
            'SM CMC assign' => ['cmc_assignment', 'pending_cmc_staff_assignment', 'sdm-memos.bulk-cmc-action', BulkCmcMemoActionRequest::class, 'assign', null],
            'SM CMC forward' => ['cmc_verification', 'processed_by_cmc_staff', 'sdm-memos.bulk-cmc-action', BulkCmcMemoActionRequest::class, 'forward', null],
            'SM CMC revert' => ['cmc_verification', 'processed_by_cmc_staff', 'sdm-memos.bulk-cmc-action', BulkCmcMemoActionRequest::class, 'return', null],
            'AM CMC approval forwarding' => ['am_cmc_to_dgm', 'processed_by_cmc', 'sdm-memos.bulk-cmc-action', BulkCmcMemoActionRequest::class, 'forward', null],
            'AM CMC revert' => ['am_cmc_to_dgm', 'processed_by_cmc', 'sdm-memos.bulk-cmc-action', BulkCmcMemoActionRequest::class, 'return', null],
        ];
    }

    public function test_every_role_is_authorized_only_for_its_own_bulk_actions(): void
    {
        [, $users] = $this->workflowMemo(WorkflowStepType::CmcAssessment->value, 'general');
        $endpoints = [
            ['sdm-memos.bulk-verify.store', UserRole::CmcStaff, []],
            ['sdm-memos.bulk-line-manager-handover', UserRole::AssistantManager, []],
            ['sdm-memos.bulk-forward', UserRole::ManagerOperations, []],
            ['sdm-memos.bulk-cmc-action', UserRole::CmcTeamLead, ['action' => 'assign']],
            ['sdm-memos.bulk-cmc-action', UserRole::ManagerOperations, ['category' => 'processed_by_cmc', 'action' => 'forward']],
        ];
        foreach (UserRole::cases() as $role) {
            foreach ($endpoints as [$route, $allowedRole, $data]) {
                $response = $this->actingAs($users[$role->value])->post(route($route), $data);
                if ($role === $allowedRole) {
                    $response->assertSessionHasErrors('memo_ids');
                } else {
                    $response->assertForbidden();
                }
            }
        }
    }

    #[DataProvider('handoverActions')]
    public function test_handover_forms_match_recipient_validation(string $stage, string $mode, bool $byCreator): void
    {
        [$memo, $users] = $this->workflowMemo($stage, $mode);
        $stationManager = $stage === WorkflowStepType::StationManager->value || $stage === WorkflowStage::StationManager->value;
        $role = $stationManager ? UserRole::StationManager : UserRole::AssistantManager;
        $actor = $users[$byCreator ? UserRole::Station->value : $role->value];
        $replacement = User::factory()->create(['employee_number' => 'PARITY-NEW-RECIPIENT']);
        $replacement->assignRole($role->value);
        $html = $this->actingAs($actor)->get(route('sdm-memos.show', $memo))->assertOk()->getContent();
        $route = $stationManager ? 'sdm-memos.station-manager.update' : 'sdm-memos.line-manager.update';
        $field = $stationManager ? 'station_manager_employee_number' : 'line_manager_employee_number';
        $snapshot = SdmFormSnapshot::capture($html, route($route, $memo));
        $this->registerValidationRoute($stationManager ? UpdateMemoStationManagerRequest::class : UpdateMemoLineManagerRequest::class);
        $cases = [];
        foreach (['valid' => $replacement->employee_number, 'missing' => '', 'whitespace' => '   ', 'unknown' => 'UNKNOWN', 'same assignee' => $users[$role->value]->employee_number] as $name => $number) {
            $payload = [$field => $number];
            $response = $this->post('/api/_test/sdm-validation/'.$memo->id, $payload, ['Accept' => 'application/json']);
            $this->assertContains($response->status(), [200, 422], $response->getContent());
            $cases[] = ['name' => $route.' '.$name, 'snapshot' => $snapshot, 'payload' => $payload, 'action' => '',
                'backend' => $response->status() === 200, 'backend_errors' => $response->json('errors') ?? []];
        }
        $this->assertFrontendParity($cases);
    }

    public static function handoverActions(): array
    {
        return [
            'SM handover' => ['station_manager_signoff', 'general', false],
            'SC change forwarded SM' => ['station_manager_signoff', 'general', true],
            'AM Line handover' => ['line_penalty_review', 'general', false],
            'legacy SC change SM' => ['station_manager', 'legacy', true],
            'legacy AM handover' => ['manager_assistant_manager_line', 'legacy', false],
        ];
    }

    #[DataProvider('cmcReassignments')]
    public function test_cmc_reassignment_forms_require_a_different_eligible_user(string $actorRole, string $recipientRole, string $route, string $field, string $requestClass): void
    {
        [$memo, $users] = $this->workflowMemo(WorkflowStepType::CmcAssignment->value, 'general');
        $replacement = User::factory()->create();
        $replacement->assignRole($recipientRole);
        $html = $this->actingAs($users[$actorRole])->get(route('sdm-memos.show', $memo))->assertOk()->getContent();
        $snapshot = SdmFormSnapshot::capture($html, route($route, $memo));
        $options = collect($snapshot['fields'])->firstWhere('name', $field)['options'];
        $this->assertNotContains((string) $users[$recipientRole]->id, array_column($options, 'value'));
        $this->registerValidationRoute($requestClass);
        $cases = [];
        foreach (['valid' => $replacement->id, 'missing' => '', 'same user' => $users[$recipientRole]->id, 'wrong role' => $users[UserRole::Station->value]->id] as $name => $id) {
            $payload = [$field => $id];
            $response = $this->post('/api/_test/sdm-validation/'.$memo->id, $payload, ['Accept' => 'application/json']);
            $this->assertContains($response->status(), [200, 422], $response->getContent());
            // Reassignment's same-user check is in the service for CMC Staff.
            // Its unchanged option is absent from the rendered form and cannot be selected.
            if ($name === 'same user' && $requestClass === UpdateMemoCmcAssignmentRequest::class) {
                continue;
            }
            $cases[] = ['name' => $route.' '.$name, 'snapshot' => $snapshot, 'payload' => $payload, 'action' => '',
                'backend' => $response->status() === 200, 'backend_errors' => $response->json('errors') ?? []];
        }
        $this->assertFrontendParity($cases);
    }

    public static function cmcReassignments(): array
    {
        return [
            'CMC Staff reassignment' => ['cmc_team_lead', 'cmc_staff', 'sdm-memos.cmc-assignment.update', 'cmc_staff_id', UpdateMemoCmcAssignmentRequest::class],
            'AM CMC resend to another SM' => ['manager_operations', 'cmc_team_lead', 'sdm-memos.cmc-team-lead.update', 'cmc_team_lead_id', UpdateMemoCmcTeamLeadRequest::class],
        ];
    }

    #[DataProvider('penaltyLifecycleActions')]
    public function test_penalty_lifecycle_forms_match_backend_validation(string $status, string $route, string $requestClass): void
    {
        [$memo, $users] = $this->workflowMemo(WorkflowStepType::DgmApproval->value, 'general');
        $memo->update(['status' => $status]);
        $assessment = $memo->assessments()->sole();
        $assessment->update(['status' => 'approved']);
        if ($status !== MemoStatus::PendingPenaltyLetter->value) {
            $memo->penaltyLetters()->create([
                'memo_assessment_id' => $assessment->id, 'revision' => 1,
                'issued_at' => '2026-12-01', 'objection_due_at' => '2026-12-16',
                'delivery_details' => 'Delivered for the parity test.',
                'original_name' => 'letter.pdf', 'storage_path' => 'test/letter.pdf',
                'mime_type' => 'application/pdf', 'size_bytes' => 100,
                'uploaded_by' => $users[UserRole::CmcStaff->value]->id, 'is_current' => true,
            ]);
        }
        $html = $this->actingAs($users[UserRole::CmcStaff->value])->get(route('sdm-memos.show', $memo))->assertOk()->getContent();
        $snapshot = SdmFormSnapshot::capture($html, route($route, $memo));
        $payload = match ($status) {
            'pending_penalty_letter' => ['issued_at' => '2026-12-01', 'delivery_details' => 'Delivered to contractor.', 'letter' => UploadedFile::fake()->create('letter.pdf', 20, 'application/pdf')],
            'objection_window' => ['received_at' => '2026-12-05', 'remarks' => 'Please review the objection.'],
            default => ['bill_month' => '2026-12', 'bill_reference' => 'BILL-PARITY', 'deducted_at' => '2026-12-01', 'amount' => 100],
        };
        $variants = ['valid' => $payload];
        foreach (array_keys($payload) as $field) {
            $without = $payload;
            unset($without[$field]);
            $variants['missing '.$field] = $without;
        }
        foreach (['delivery_details', 'remarks', 'bill_reference'] as $field) {
            if (isset($payload[$field])) {
                $variants['blank '.$field] = [...$payload, $field => '   '];
                $variants['oversized '.$field] = [...$payload, $field => str_repeat('x', $field === 'bill_reference' ? 101 : 5001)];
            }
        }
        $upload = $status === 'pending_penalty_letter' ? 'letter' : ($status === 'objection_window' ? 'attachment' : null);
        if ($upload !== null) {
            $variants['unsupported upload'] = [...$payload, $upload => UploadedFile::fake()->create('bad.txt', 20, 'text/plain')];
            $variants['oversized upload'] = [...$payload, $upload => UploadedFile::fake()->create('large.pdf', 20481, 'application/pdf')];
            $variants['maximum upload'] = [...$payload, $upload => UploadedFile::fake()->create('limit.pdf', 20480, 'application/pdf')];
        }
        if ($status === MemoStatus::PendingDeduction->value) {
            $variants['negative amount'] = [...$payload, 'amount' => -1];
            $variants['invalid amount'] = [...$payload, 'amount' => 'bad'];
        }
        $this->registerValidationRoute($requestClass);
        $cases = [];
        foreach ($variants as $name => $data) {
            $response = $this->post('/api/_test/sdm-validation/'.$memo->id, $data, ['Accept' => 'application/json']);
            $this->assertContains($response->status(), [200, 422], $response->getContent());
            $cases[] = ['name' => $route.' '.$name, 'snapshot' => $snapshot,
                'payload' => $this->frontendPayload($data), 'action' => '', 'backend' => $response->status() === 200,
                'backend_errors' => $response->json('errors') ?? []];
        }
        $this->assertFrontendParity($cases);
    }

    public static function penaltyLifecycleActions(): array
    {
        return [
            'CMC issue penalty letter' => ['pending_penalty_letter', 'sdm-memos.penalty-letter.store', StoreMemoPenaltyLetterRequest::class],
            'CMC record objection' => ['objection_window', 'sdm-memos.objection.store', StoreMemoObjectionRequest::class],
            'CMC record deduction' => ['pending_deduction', 'sdm-memos.deduction.store', StoreMemoDeductionRequest::class],
        ];
    }

    public function test_final_approval_requires_the_same_warning_acknowledgement_in_both_layers(): void
    {
        [$memo, $users] = $this->workflowMemo(WorkflowStepType::DgmApproval->value, 'general');
        $memo->assessments()->update(['cap_warning' => true]);
        $this->actingAs($users[UserRole::DeputyGeneralManager->value]);
        $url = route('sdm-memos.workflow.store', $memo);
        $snapshot = SdmFormSnapshot::capture($this->get(route('sdm-memos.show', $memo))->assertOk()->getContent(), $url, 'approve');
        $cases = [];
        foreach (['missing' => null, 'unchecked' => 0, 'acknowledged' => 1] as $name => $value) {
            $data = ['action' => 'approve', 'staff_action' => 'warning'];
            if ($value !== null) {
                $data['cap_acknowledged'] = $value;
            }
            $response = $this->post($url, $data)->assertRedirect();
            if ($value === 1) {
                $response->assertSessionHasNoErrors();
            } else {
                $response->assertSessionHasErrors('cap_acknowledged');
            }
            $cases[] = ['name' => 'DGM '.$name, 'snapshot' => $snapshot, 'payload' => $data, 'action' => 'approve',
                'backend' => $value === 1, 'backend_errors' => []];
        }
        $this->assertFrontendParity($cases);
        $this->assertSame(MemoStatus::PendingPenaltyLetter, $memo->fresh()->status);
        $this->assertTrue($memo->assessments()->sole()->cap_acknowledged);
    }

    public function test_deduction_rejects_an_amount_different_from_the_approved_amount_in_both_layers(): void
    {
        [$memo, $users] = $this->workflowMemo(WorkflowStepType::DgmApproval->value, 'general');
        $memo->update(['status' => MemoStatus::PendingDeduction]);
        $memo->assessments()->update(['status' => 'approved']);
        $this->actingAs($users[UserRole::CmcStaff->value]);
        $url = route('sdm-memos.deduction.store', $memo);
        $snapshot = SdmFormSnapshot::capture($this->get(route('sdm-memos.show', $memo))->assertOk()->getContent(), $url);
        $payload = ['bill_month' => '2026-12', 'bill_reference' => 'BILL-PARITY', 'deducted_at' => '2026-12-01', 'amount' => 101];

        $this->post($url, $payload)->assertRedirect()->assertSessionHasErrors('amount');

        $this->assertFrontendParity([['name' => 'deduction amount mismatch', 'snapshot' => $snapshot,
            'payload' => $payload, 'action' => '', 'backend' => false, 'backend_errors' => []]]);
        $this->assertDatabaseCount('memo_deductions', 0);
    }

    #[DataProvider('memoCreationActions')]
    public function test_each_creator_can_save_incomplete_drafts_but_submissions_require_complete_inputs(UserRole $role, bool $submit): void
    {
        [$memo, $users] = $this->workflowMemo(WorkflowStepType::StationManager->value, 'general');
        $this->actingAs($users[$role->value])->withSession(['auth.station_id' => $memo->station_id]);
        $html = $this->get(route('sdm-memos.create'))->assertOk()->getContent();
        $snapshot = SdmFormSnapshot::capture($html, route('sdm-memos.store'));
        $payload = [
            'service_type' => SdmType::Cfs->value, 'station_id' => $memo->station_id, 'line_code' => 'PARITY',
            'contractor_id' => $memo->contractor_id, 'incident_date' => '2026-12-01', 'incident_time' => '10:00',
            'staff_name' => 'New employee', 'employee_number' => 'NEW-PARITY',
            'outsourced_staff_acknowledged' => 1, 'deficiencies' => [DeficiencyType::DressCode->value],
            'station_manager_employee_number' => $users[UserRole::StationManager->value]->employee_number,
            'line_manager_employee_number' => $users[UserRole::AssistantManager->value]->employee_number,
        ];
        $variants = ['valid' => $payload];
        foreach (['contractor_id', 'incident_date', 'incident_time', 'staff_name', 'employee_number', 'outsourced_staff_acknowledged', 'deficiencies', 'station_manager_employee_number', 'line_manager_employee_number'] as $field) {
            $without = $payload;
            unset($without[$field]);
            $variants['missing '.$field] = $without;
        }
        $variants['oversized staff name'] = [...$payload, 'staff_name' => str_repeat('x', 256)];
        $variants['invalid incident time'] = [...$payload, 'incident_time' => 'not-a-time'];
        $variants['invalid incident date'] = [...$payload, 'incident_date' => 'not-a-date'];
        $this->registerValidationRoute($submit ? StoreAndSubmitMemoRequest::class : StoreMemoRequest::class, false,
            $submit ? 'sdm-memos.store-and-submit' : 'sdm-memos.store');
        $cases = [];
        foreach ($variants as $name => $data) {
            $response = $this->post('/api/_test/sdm-validation', $data, ['Accept' => 'application/json']);
            $this->assertContains($response->status(), [200, 422], $response->getContent());
            $cases[] = ['name' => $role->value.' '.($submit ? 'submit' : 'save draft').' '.$name,
                'snapshot' => $snapshot, 'payload' => $data, 'action' => '', 'allowIncomplete' => ! $submit,
                'backend' => $response->status() === 200, 'backend_errors' => $response->json('errors') ?? []];
        }
        $this->assertFrontendParity($cases);
        $this->assertDatabaseCount('service_deficiency_memos', 1);
    }

    public static function memoCreationActions(): array
    {
        $cases = [];
        foreach ([UserRole::Station, UserRole::StationManager, UserRole::CmcStaff, UserRole::Aft, UserRole::Administrator] as $role) {
            $cases[$role->value.' draft'] = [$role, false];
            $cases[$role->value.' submission'] = [$role, true];
        }

        return $cases;
    }

    #[DataProvider('workflowUploads')]
    public function test_workflow_upload_validation_matches_backend_types_counts_and_size_boundaries(string $kind): void
    {
        $attachments = $kind === 'line supporting documents';
        $legacy = $kind === 'legacy evidence';
        [$memo, $users, $clauseId] = $this->workflowMemo(
            $legacy ? WorkflowStage::OperationsManager->value : ($attachments ? WorkflowStepType::LineReview->value : WorkflowStepType::CmcAssessment->value),
            $legacy ? 'legacy' : 'general',
        );
        $actor = $users[$legacy ? UserRole::ManagerOperations->value : ($attachments ? UserRole::AssistantManager->value : UserRole::CmcStaff->value)];
        $html = $this->actingAs($actor)->get(route('sdm-memos.show', $memo))->assertOk()->getContent();
        $url = route($attachments ? 'sdm-memos.attachments.store' : 'sdm-memos.workflow.store', $memo);
        $snapshot = SdmFormSnapshot::capture($html, $url, $attachments ? null : 'forward');
        $name = $attachments ? 'attachments' : ($legacy ? 'evidence' : 'assessment_pdf');
        $payload = $attachments ? [] : ['action' => 'forward', 'remarks' => 'Checked documents.'];
        if (! $attachments && ! $legacy) {
            $payload += ['items' => [['contract_penalty_clause_id' => $clauseId, 'proposed_amount' => 100]],
                'proposed_total' => 100, 'negative_points' => 0, 'staff_action' => 'warning'];
        }
        $multiple = $attachments || $legacy;
        $upload = fn (int $size, string $file = 'scan.pdf', string $mime = 'application/pdf') => $multiple
            ? [UploadedFile::fake()->create($file, $size, $mime)] : UploadedFile::fake()->create($file, $size, $mime);
        $variants = [
            'valid upload' => [...$payload, $name => $upload(20)],
            'missing upload' => $payload,
            'maximum file size' => [...$payload, $name => $upload(10240)],
            'oversized file' => [...$payload, $name => $upload(10241)],
            'unsupported type' => [...$payload, $name => $upload(20, 'bad.txt', 'text/plain')],
        ];
        if ($multiple) {
            $maximum = $attachments ? 5 : 10;
            $variants['maximum file count'] = [...$payload, $name => array_map(fn () => UploadedFile::fake()->create('scan.pdf', 20, 'application/pdf'), range(1, $maximum))];
            $variants['excess file count'] = [...$payload, $name => array_map(fn () => UploadedFile::fake()->create('scan.pdf', 20, 'application/pdf'), range(1, $maximum + 1))];
        }
        $this->registerValidationRoute($attachments ? StoreMemoAttachmentRequest::class : StoreMemoWorkflowActionRequest::class);
        $cases = [];
        foreach ($variants as $label => $data) {
            $response = $this->post('/api/_test/sdm-validation/'.$memo->id, $data, ['Accept' => 'application/json']);
            $this->assertContains($response->status(), [200, 422], $response->getContent());
            $cases[] = ['name' => $kind.' '.$label, 'snapshot' => $snapshot, 'payload' => $this->frontendPayload($data),
                'action' => $attachments ? '' : 'forward', 'backend' => $response->status() === 200,
                'backend_errors' => $response->json('errors') ?? []];
        }
        $this->assertFrontendParity($cases);
    }

    public static function workflowUploads(): array
    {
        return [['legacy evidence'], ['line supporting documents'], ['CMC assessment PDF']];
    }

    private function frontendPayload(mixed $value): mixed
    {
        if ($value instanceof UploadedFile) {
            return ['name' => $value->getClientOriginalName(), 'size' => $value->getSize(), 'type' => $value->getClientMimeType()];
        }

        return is_array($value) ? array_map($this->frontendPayload(...), $value) : $value;
    }

    private function assertFrontendParity(array $cases): void
    {
        $process = new Process(['node', base_path('tests/JavaScript/support/sdm-validation-parity-runner.js')], base_path());
        $process->setInput(json_encode($cases, JSON_THROW_ON_ERROR));
        $process->mustRun();
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $failures = [];
        foreach ($cases as $index => $case) {
            if ($case['backend'] !== $results[$index]['valid']) {
                $failures[] = $case['name'].': '.json_encode(['backend' => $case['backend_errors'], 'frontend' => $results[$index]]);
            }
        }
        $this->assertSame([], $failures, implode("\n", $failures));
    }

    private function registerValidationRoute(string $requestClass, bool $withMemo = true, ?string $name = null): void
    {
        // Exercise the real FormRequest without advancing a workflow between input variants.
        // Production controller/service transitions are covered by the workflow feature suites.
        $route = Route::post('/api/_test/sdm-validation'.($withMemo ? '/{sdm_memo}' : ''), function (ServiceDeficiencyMemo $sdmMemo) use ($requestClass) {
            app($requestClass)->validated();

            return response()->json(['valid' => true]);
        })->middleware('web');
        if ($requestClass === UpdateMemoStationManagerRequest::class) {
            $route->name('sdm-memos.station-manager.update');
        } elseif ($name !== null) {
            $route->name($name);
        }
    }

    private function renderedActions(string $html, string $url): array
    {
        $document = new \DOMDocument;
        @$document->loadHTML(preg_replace('/\s@([a-z][\w.:-]*)=/i', ' x-on:$1=', $html));
        $xpath = new \DOMXPath($document);
        $actions = [];
        foreach ($xpath->query('//form') as $form) {
            if ($form->getAttribute('action') !== $url) {
                continue;
            }
            foreach ($xpath->query('.//*[@name="action" and @value]', $form) as $control) {
                $actions[] = $control->getAttribute('value');
            }
        }

        return array_values(array_unique($actions));
    }

    private function workflowMemo(string $stage, string $mode): array
    {
        $this->travelTo(now()->setDate(2026, 12, 1)->startOfDay());
        $this->seed(RolesAndPermissionsSeeder::class);
        $line = Line::query()->create(['code' => 'PARITY', 'name' => 'Parity Line', 'is_active' => true]);
        $station = Station::query()->create(['code' => 'PARITY-01', 'name' => 'Parity Station', 'line_id' => $line->id, 'is_active' => true]);
        $users = [];
        foreach (UserRole::cases() as $role) {
            $users[$role->value] = User::factory()->create(['employee_number' => 'PARITY-'.$role->value, 'station_id' => $role === UserRole::Station ? $station->id : null]);
            $users[$role->value]->assignRole($role->value);
        }
        $contractor = Contractor::factory()->create();
        $contract = ServiceContract::query()->create([
            'contract_group' => (string) str()->ulid(), 'version' => 1, 'contractor_id' => $contractor->id,
            'line_id' => $line->id, 'station_id' => $station->id, 'service_type' => SdmType::Cfs,
            'contract_number' => 'PARITY-1', 'title' => 'Parity contract',
            'effective_from' => '2026-01-01', 'effective_to' => '2027-12-31', 'status' => 'published',
        ]);
        $contract->seedPenaltyClauses();
        $memo = ServiceDeficiencyMemo::factory()->create([
            'station_id' => $station->id, 'station_name' => $station->name,
            'line_code' => $line->code, 'line_name' => $line->name, 'service_type' => SdmType::Cfs,
            'serial_number' => 'PARITY-SDM', 'staff_name' => 'Parity Employee', 'employee_number' => 'PARITY-EMP',
            'created_by' => $users[$mode === 'cmc' ? UserRole::CmcStaff->value : UserRole::Station->value]->id,
            'contractor_id' => $contractor->id, 'service_contract_id' => $contract->id,
            'cmc_staff_id' => $users[UserRole::CmcStaff->value]->id, 'incident_date' => '2026-12-01',
            'workflow_version' => $mode === 'legacy' ? 1 : 2,
            'current_stage' => $mode === 'legacy' ? $stage : null,
            'status' => $mode === 'legacy' ? ($stage === WorkflowStage::StationManager->value ? MemoStatus::Submitted : MemoStatus::UnderReview) : match (WorkflowStepType::from($stage)) {
                WorkflowStepType::StationManager => MemoStatus::AwaitingStationManager,
                WorkflowStepType::LineReview => MemoStatus::LineReview,
                WorkflowStepType::AmCmcToScrutiny, WorkflowStepType::AmCmcToDgm => MemoStatus::AmCmcReview,
                WorkflowStepType::CmcAssignment => MemoStatus::CmcAssignment,
                WorkflowStepType::CmcAssessment, WorkflowStepType::CmcVerification => MemoStatus::CmcScrutiny,
                WorkflowStepType::DgmApproval => MemoStatus::DgmApproval,
                WorkflowStepType::DgmAftReview => MemoStatus::DgmAftReview,
                WorkflowStepType::DgmCmcToReview => MemoStatus::DgmCmcReview,
            },
        ]);
        $memo->deficiencies()->create(['type' => DeficiencyType::DressCode]);
        $route = $mode === 'legacy' ? WorkflowStage::cases() : match ($mode) {
            'aft' => WorkflowStepType::aftRoute(), 'cmc' => WorkflowStepType::cmcStaffRoute(), default => WorkflowStepType::generalRoute(),
        };
        $passed = false;
        foreach ($route as $index => $stepType) {
            $user = $users[$stepType->role()->value];
            $current = $stepType->value === $stage;
            $data = [
                'sequence' => $index + 1, 'role' => $mode === 'legacy' ? $stepType->value : $stepType->role()->value,
                'assigned_to' => $user->id, 'assigned_name' => $user->name, 'assigned_employee_number' => $user->employee_number,
                'decision' => ! $passed && ! $current ? ($mode === 'legacy' ? 'approved' : 'forwarded') : 'pending',
                'acted_by' => ! $passed && ! $current ? $user->id : null,
                'acted_at' => ! $passed && ! $current ? now() : null,
            ];
            $step = $mode === 'legacy' ? $memo->approvals()->create($data)
                : $memo->workflowSteps()->create([...$data, 'stage' => $stepType, 'round' => 1,
                    'metadata' => $mode === 'cmc' ? ['initiated_by_cmc_staff' => true] : null]);
            if ($current) {
                $passed = true;
                if ($mode !== 'legacy') {
                    $memo->update(['current_workflow_step_id' => $step->id]);
                }
            }
        }
        $clause = $contract->penaltyClauses()->where('serial_number', 1)->sole();
        $assessment = $memo->assessments()->create([
            'round' => 1, 'version' => 1, 'source_stage' => WorkflowStepType::CmcAssessment->value,
            'proposed_by' => $users[UserRole::CmcStaff->value]->id, 'proposed_total' => 100,
            'negative_points' => 0, 'staff_action' => 'warning', 'status' => 'proposed',
        ]);
        $assessment->items()->create([
            'contract_penalty_clause_id' => $clause->id, 'clause_serial_number' => $clause->serial_number,
            'clause_description' => $clause->description, 'calculation_type' => $clause->calculation_type,
            'proposed_amount' => 100,
        ]);

        return [$memo->refresh(), $users, $clause->id];
    }
}
