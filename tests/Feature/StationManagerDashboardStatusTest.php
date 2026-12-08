<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class StationManagerDashboardStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_dropdown_offers_the_six_station_manager_status_filters(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $manager = $this->manager();

        $response = $this->actingAs($manager)->get(route('dashboard'))->assertOk();

        $document = new \DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $options = (new \DOMXPath($document))->query('//select[@name="status"]/option');
        $this->assertSame([
            '' => 'All statuses',
            'submitted_by_sc' => 'Submitted By SC',
            'pending_at_current_user' => 'Pending at the current user level',
            'forwarded_to_am' => 'Forwarded to AM/Manager (Line)',
            'cancelled_by_am' => 'Cancelled by AM/Manager (Line)',
            'processed_by_am' => 'Processed By AM/Manager (Line)',
            'returned_by_am' => 'Returned By AM/Manager (Line)',
        ], collect(iterator_to_array($options))->mapWithKeys(
            fn (\DOMElement $option): array => [$option->getAttribute('value') => trim($option->textContent)],
        )->all());
    }

    #[TestWith([1, 'submitted_by_sc', ['pending', 'forwarded', 'cancelled', 'processed', 'returned'], 0])]
    #[TestWith([2, 'submitted_by_sc', ['pending', 'forwarded', 'cancelled', 'processed', 'returned'], 0])]
    #[TestWith([1, 'pending_at_current_user', ['pending', 'returned'], 0])]
    #[TestWith([2, 'pending_at_current_user', ['pending', 'returned'], 0])]
    #[TestWith([1, 'forwarded_to_am', ['forwarded', 'cancelled', 'processed', 'returned', 'generated'], 1])]
    #[TestWith([2, 'forwarded_to_am', ['forwarded', 'cancelled', 'processed', 'returned', 'generated'], 1])]
    #[TestWith([1, 'cancelled_by_am', ['cancelled'], 0])]
    #[TestWith([2, 'cancelled_by_am', ['cancelled'], 0])]
    #[TestWith([1, 'processed_by_am', ['processed'], 0])]
    #[TestWith([2, 'processed_by_am', ['processed'], 0])]
    #[TestWith([1, 'returned_by_am', ['returned'], 0])]
    #[TestWith([2, 'returned_by_am', ['returned'], 0])]
    public function test_status_filters_records_and_metrics_for_only_the_current_sm(
        int $version, string $status, array $expected, int $generatedCount,
    ): void {
        $this->travelTo('2026-09-21 12:00:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $manager = $this->manager();
        $otherManager = $this->manager();
        $lineManager = User::factory()->create();
        $station = Station::query()->create(['code' => 'SM-FILTER', 'name' => 'Filter station', 'is_active' => true]);
        $controller = User::factory()->create();
        $controller->assignRole(UserRole::Station->value);
        $memos = [];
        foreach (['pending', 'forwarded', 'cancelled', 'processed', 'returned', 'generated'] as $state) {
            $memos[$state] = $this->memo($manager, $lineManager, $controller, $station, $version, $state);
            $this->memo($otherManager, $lineManager, $controller, $station, $version, $state);
        }
        $this->memo($manager, $lineManager, $controller, $station, $version, 'processed')
            ->update(['service_type' => SdmType::Ticketing]);
        $this->memo($manager, $lineManager, $controller, $station, $version, 'processed')
            ->update(['submitted_at' => '2026-08-18 09:00:00']);
        $expectedIds = collect($expected)->map(fn (string $state): int => $memos[$state]->id)->sortDesc()->values()->all();

        $response = $this->actingAs($manager)->get(route('dashboard', [
            'date_from' => '2026-09-01', 'date_to' => '2026-09-30',
            'service_type' => SdmType::Cfs->value, 'status' => $status,
        ]))->assertOk()->assertSessionHasNoErrors();

        $dashboard = $response->viewData('stationManagerDashboard');
        $this->assertSame($expectedIds, $dashboard['recent_sdms']->modelKeys());
        $this->assertSame(count($expected), $dashboard['total_submitted']);
        $this->assertSame($generatedCount, $dashboard['generated_count']);
        $this->assertSame(count(array_diff($expected, ['pending'])), $dashboard['forwarded_count']);
        $this->assertSame(count(array_diff($expected, ['pending'])), collect($dashboard['monthly_trend']['datasets'])->sum(
            fn (array $dataset): int => $dataset['data'][5],
        ));
        $this->assertSame(count($expected), array_sum($dashboard['station_distribution']['counts']));
        $this->assertSame(count($expected), array_sum($dashboard['service_distribution']['counts']));
        $this->assertSame($status, $dashboard['filters']['status']);
        $response->assertSee('value="'.$status.'" selected', false);
    }

    #[TestWith(['cancelled', 'cancelled_by_am'])]
    #[TestWith(['processed', 'processed_by_am'])]
    #[TestWith(['returned', 'returned_by_am'])]
    public function test_am_actions_on_another_sms_handoff_are_excluded_after_reassignment(string $state, string $status): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $manager = $this->manager();
        $previousManager = $this->manager();
        $lineManager = User::factory()->create();
        $station = Station::query()->create(['code' => 'REASSIGNED', 'name' => 'Reassigned station', 'is_active' => true]);
        $controller = User::factory()->create();
        $memo = $this->memo($previousManager, $lineManager, $controller, $station, 2, $state);
        $step = $memo->workflowSteps()->create([
            'round' => 3, 'sequence' => 5, 'stage' => WorkflowStepType::StationManager,
            'role' => UserRole::StationManager->value, 'assigned_to' => $manager->id,
            'assigned_name' => $manager->name, 'assigned_employee_number' => $manager->employee_number,
            'decision' => 'pending',
        ]);
        $memo->update(['current_workflow_step_id' => $step->id]);

        $this->actingAs($manager)->get(route('dashboard', [
            'date_from' => '2026-09-01', 'date_to' => '2026-09-30', 'status' => $status,
        ]))->assertOk()->assertViewHas('stationManagerDashboard', fn (array $dashboard): bool => $dashboard['recent_sdms']->isEmpty() && $dashboard['total_submitted'] === 0);
    }

    public function test_submitted_by_sc_uses_the_recorded_origin_and_falls_back_to_the_creator_for_older_memos(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $manager = $this->manager();
        $controller = User::factory()->create();
        $controller->assignRole(UserRole::Station->value);
        $station = Station::query()->create(['code' => 'SC-ORIGIN', 'name' => 'Origin station', 'is_active' => true]);
        $lineManager = User::factory()->create();
        $olderMemo = $this->memo($manager, $lineManager, $controller, $station, 2, 'pending');
        $olderMemo->update(['created_by_station_controller' => null]);
        $formerController = User::factory()->create();
        $recordedMemo = $this->memo($manager, $lineManager, $formerController, $station, 2, 'pending');
        $notScMemo = $this->memo($manager, $lineManager, $controller, $station, 2, 'pending');
        $notScMemo->update(['created_by_station_controller' => false]);

        $this->actingAs($manager)->get(route('dashboard', [
            'date_from' => '2026-09-01', 'date_to' => '2026-09-30', 'status' => 'submitted_by_sc',
        ]))->assertOk()->assertViewHas('stationManagerDashboard', fn (array $dashboard): bool => $dashboard['recent_sdms']->modelKeys() === [$recordedMemo->id, $olderMemo->id]);
    }

    #[TestWith(['draft'])]
    #[TestWith(['am_cmc_review'])]
    #[TestWith(['unknown_status'])]
    public function test_sm_dashboard_rejects_statuses_outside_its_dropdown(string $status): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->actingAs($this->manager())->get(route('dashboard', ['status' => $status]))
            ->assertSessionHasErrors('status');
    }

    private function manager(): User
    {
        $manager = User::factory()->create();
        $manager->assignRole(UserRole::StationManager->value);

        return $manager;
    }

    private function memo(User $manager, User $lineManager, User $controller, Station $station, int $version, string $state): ServiceDeficiencyMemo
    {
        $memo = ServiceDeficiencyMemo::factory()->create([
            'station_id' => $station->id, 'station_name' => $station->name,
            'service_type' => SdmType::Cfs, 'workflow_version' => $version,
            'created_by' => $state === 'generated' ? $manager->id : $controller->id,
            'created_by_station_controller' => $state !== 'generated',
            'submitted_at' => '2026-09-18 09:00:00',
            'status' => match ($state) {
                'pending', 'returned' => $version === 2 ? MemoStatus::AwaitingStationManager : MemoStatus::Submitted,
                'cancelled' => MemoStatus::Cancelled,
                'processed' => $version === 2 ? MemoStatus::AmCmcReview : MemoStatus::UnderReview,
                default => $version === 2 ? MemoStatus::LineReview : MemoStatus::UnderReview,
            },
            'current_stage' => in_array($state, ['pending', 'returned'], true)
                ? WorkflowStage::StationManager : WorkflowStage::LineManager,
        ]);
        $pendingSm = $state === 'pending' || ($version === 1 && $state === 'returned');
        $smAttributes = [
            'sequence' => 1, 'assigned_to' => $manager->id, 'assigned_name' => $manager->name,
            'assigned_employee_number' => $manager->employee_number,
            'decision' => $pendingSm ? 'pending' : ($version === 2 ? 'forwarded' : 'approved'),
            'acted_by' => $pendingSm ? null : $manager->id,
            'acted_at' => $pendingSm ? null : '2026-09-18 10:00:00',
        ];
        $lineAttributes = [
            'sequence' => 2, 'assigned_to' => $lineManager->id, 'assigned_name' => $lineManager->name,
            'assigned_employee_number' => $lineManager->employee_number,
            'decision' => match ($state) {
                'cancelled' => $version === 2 ? 'cancelled' : 'rejected',
                'processed' => $version === 2 ? 'forwarded' : 'approved',
                'returned' => $version === 2 ? 'returned' : 'pending',
                default => 'pending',
            },
            'acted_by' => in_array($state, ['cancelled', 'processed', 'returned'], true) ? $lineManager->id : null,
            'acted_at' => in_array($state, ['cancelled', 'processed', 'returned'], true) ? '2026-09-18 11:00:00' : null,
        ];
        if ($version === 2) {
            $sm = $memo->workflowSteps()->create([...$smAttributes, 'round' => 1,
                'stage' => WorkflowStepType::StationManager, 'role' => UserRole::StationManager->value]);
            $line = $memo->workflowSteps()->create([...$lineAttributes, 'round' => 1,
                'stage' => WorkflowStepType::LineReview, 'role' => UserRole::AssistantManager->value]);
            if ($state === 'returned') {
                $sm = $memo->workflowSteps()->create([...$smAttributes, 'round' => 2, 'sequence' => 3,
                    'stage' => WorkflowStepType::StationManager, 'role' => UserRole::StationManager->value,
                    'decision' => 'pending', 'acted_by' => null, 'acted_at' => null]);
                $memo->workflowSteps()->create([...$lineAttributes, 'round' => 2, 'sequence' => 4,
                    'stage' => WorkflowStepType::LineReview, 'role' => UserRole::AssistantManager->value,
                    'decision' => 'pending', 'acted_by' => null, 'acted_at' => null]);
            }
            $memo->update(['current_workflow_step_id' => in_array($state, ['pending', 'returned'], true) ? $sm->id : $line->id]);
        } else {
            $memo->approvals()->create([...$smAttributes, 'role' => WorkflowStage::StationManager]);
            $memo->approvals()->create([...$lineAttributes, 'role' => WorkflowStage::LineManager]);
            if ($state === 'returned') {
                $memo->auditLogs()->create([
                    'actor_id' => $lineManager->id, 'event' => 'memo.workflow.return',
                    'before_values' => ['station_manager_action' => ['acted_by' => $manager->id, 'decision' => 'approved']],
                    'after_values' => ['stage' => WorkflowStage::LineManager->value, 'returned_to' => $manager->id],
                ]);
            }
        }

        return $memo;
    }
}
