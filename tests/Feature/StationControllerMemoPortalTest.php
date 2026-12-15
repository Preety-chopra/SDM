<?php

namespace Tests\Feature;

use App\Enums\DeficiencyType;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\AuditLog;
use App\Models\Contractor;
use App\Models\Feedback;
use App\Models\Line;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\RouteCollection;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class StationControllerMemoPortalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('sdm.require_contract_workflow', false);
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_station_controller_navigation_contains_only_the_three_memo_options(): void
    {
        [$controller] = $this->stationControllerWithHierarchy();

        $response = $this->actingAs($controller)->get(route('sdm-memos.create'))
            ->assertOk()
            ->assertSee('data-station-controller-navigation', false)
            ->assertSee(route('sdm-memos.create'), false)
            ->assertSee(route('sdm-memos.index'), false)
            ->assertSee(route('sdm-memos.drafts'), false)
            ->assertSee('Create New SDM')
            ->assertSee('View All')
            ->assertSee('Drafts')
            ->assertDontSee('data-app-sidebar', false)
            ->assertSee(route('feedback.inbox'), false)
            ->assertSee(route('profile.edit'), false);

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $links = (new \DOMXPath($document))->query('//nav[@data-station-controller-navigation]//a');

        $this->assertSame([
            route('sdm-memos.create'), route('sdm-memos.index'), route('sdm-memos.drafts'),
        ], array_map(fn ($link): string => $link->getAttribute('href'), iterator_to_array($links)));
    }

    public function test_station_controller_can_open_the_create_form_when_the_feedback_inbox_route_is_missing(): void
    {
        [$controller] = $this->stationControllerWithHierarchy();
        $feedback = Feedback::factory()->for($controller)->create();
        $feedback->replies()->create([
            'author_id' => User::factory()->create()->id,
            'message' => 'Please check your submission.',
        ]);

        $routes = new RouteCollection;
        foreach (Route::getRoutes() as $route) {
            if ($route->getName() !== 'feedback.inbox') {
                $routes->add($route);
            }
        }
        Route::setRoutes($routes);
        $this->app['url']->setRoutes($routes);

        $this->actingAs($controller)->get('/sdm-memos/create')
            ->assertOk()
            ->assertSee('Create New SDM')
            ->assertDontSee('My feedback')
            ->assertDontSee('unread feedback reply');
    }

    public function test_view_all_lists_only_the_latest_ten_submitted_sdms_created_by_the_station_controller(): void
    {
        [$controller, , , $stationManager] = $this->stationControllerWithHierarchy();
        $otherController = User::factory()->create();
        $otherController->assignRole(UserRole::Station->value);

        $oldest = $this->memo($controller, 'OLDEST-EXCLUDED', MemoStatus::Submitted, now()->subHours(12));
        $this->assignStationManager($oldest, $stationManager, 'pending');

        $recent = collect(range(1, 10))->map(function (int $number) use ($controller, $stationManager): ServiceDeficiencyMemo {
            $status = $number === 1 ? MemoStatus::Submitted : MemoStatus::UnderReview;
            $memo = $this->memo($controller, 'SDM-RECENT-'.str_pad((string) $number, 2, '0', STR_PAD_LEFT), $status, now()->subMinutes($number));
            $memo->deficiencies()->create(['type' => DeficiencyType::LateReporting->value]);
            $this->assignStationManager($memo, $stationManager, $status === MemoStatus::Submitted ? 'pending' : 'approved');

            return $memo;
        });

        $draft = $this->memo($controller, 'OWN-DRAFT-HIDDEN', MemoStatus::Draft, null);
        $other = $this->memo($otherController, 'OTHER-CONTROLLER-HIDDEN', MemoStatus::Submitted, now());

        $this->actingAs($controller)->get(route('sdm-memos.index'))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->count() === 10
                && $memos->every(fn (ServiceDeficiencyMemo $memo): bool => $memo->created_by === $controller->id && $memo->submitted_at !== null))
            ->assertSee('SDM serial number')
            ->assertSee('SDM deficiency')
            ->assertSee('Submitted on')
            ->assertSee('Submitted to')
            ->assertSee('Pending')
            ->assertSee('Processed by SM')
            ->assertSee($stationManager->name)
            ->assertSee($stationManager->employee_number)
            ->assertSeeText('Late reporting')
            ->assertSee(route('sdm-memos.show', $recent->first()), false)
            ->assertDontSee($oldest->serial_number)
            ->assertDontSee($draft->serial_number)
            ->assertDontSee($other->serial_number);
    }

    #[TestWith(['sdm-memos.index', MemoStatus::Submitted, 'RED', 'RED'])]
    #[TestWith(['sdm-memos.index', MemoStatus::Submitted, '1', 'L-1'])]
    #[TestWith(['sdm-memos.index', MemoStatus::Submitted, '6N', 'L-6N'])]
    #[TestWith(['sdm-memos.drafts', MemoStatus::Draft, '2', 'L-2'])]
    #[TestWith(['sdm-memos.drafts', MemoStatus::Draft, 'L-2', 'L-2'])]
    #[TestWith(['sdm-memos.drafts', MemoStatus::Draft, null, 'Red Line'])]
    public function test_station_controller_lists_line_and_station_in_separate_columns(string $route, MemoStatus $status, ?string $lineCode, string $expectedLine): void
    {
        [$controller] = $this->stationControllerWithHierarchy();
        $memo = $this->memo($controller, 'SDM-LOCATION', $status, $status === MemoStatus::Draft ? null : now());
        $memo->update(['line_code' => $lineCode]);

        $response = $this->actingAs($controller)->get(route($route))->assertOk();

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $lineHeader = '//thead/tr/th[normalize-space(.) = "Line" or .//button/span[normalize-space(.) = "Line"]]';

        $this->assertSame(1, $xpath->query($lineHeader.'/following-sibling::th[1][normalize-space(.) = "Station" or .//button/span[normalize-space(.) = "Station"]]')->length);
        $lineColumn = (int) $xpath->evaluate('count('.$lineHeader.'/preceding-sibling::th)') + 1;
        $this->assertSame($expectedLine, $xpath->evaluate("normalize-space(//tbody/tr/td[{$lineColumn}])"));
        $stationColumn = $lineColumn + 1;
        $this->assertSame('Red Station', $xpath->evaluate("normalize-space(//tbody/tr/td[{$stationColumn}])"));
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_view_all_links_serial_numbers_to_sdms_without_an_actions_column(int $workflowVersion): void
    {
        [$controller, , , $stationManager] = $this->stationControllerWithHierarchy();
        $memo = $this->submittedMemo($controller, $stationManager, $workflowVersion, 'SDM-LINK', now(), 'pending');

        $response = $this->actingAs($controller)->get(route('sdm-memos.index'))
            ->assertOk()
            ->assertDontSeeText('Actions')
            ->assertDontSee(route('sdm-memos.edit', $memo), false);

        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);

        $this->assertSame(10, $xpath->query('//thead/tr/th')->length);
        $this->assertSame(10, $xpath->query('//tbody/tr/td')->length);
        $this->assertSame(route('sdm-memos.show', $memo), $xpath->evaluate('string(//tbody/tr/td[2]/descendant::a[normalize-space(.) = "SDM-LINK"]/@href)'));
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_show_page_has_edit_for_unopened_sdms_regardless_of_submission_age(int $workflowVersion): void
    {
        $this->freezeTime();
        [$controller, , , $stationManager] = $this->stationControllerWithHierarchy();
        $pending = $this->submittedMemo($controller, $stationManager, $workflowVersion, 'EDITABLE', now()->subHour(), 'pending');
        $older = $this->submittedMemo($controller, $stationManager, $workflowVersion, 'OLDER-UNOPENED', now()->subDays(3), 'pending');
        $processed = $this->submittedMemo($controller, $stationManager, $workflowVersion, 'PROCESSED', now()->subHour(), 'approved');

        foreach ([$pending, $older] as $memo) {
            $this->actingAs($controller)->get(route('sdm-memos.show', $memo))
                ->assertOk()
                ->assertSeeText('Edit SDM')
                ->assertSee(route('sdm-memos.edit', $memo), false);
        }

        $this->get(route('sdm-memos.show', $processed))
            ->assertOk()
            ->assertDontSee(route('sdm-memos.edit', $processed), false);
    }

    #[TestWith([1, 'station'])]
    #[TestWith([2, 'station'])]
    #[TestWith([1, 'station_controller'])]
    #[TestWith([2, 'station_controller'])]
    public function test_controller_using_a_login_station_can_edit_own_submitted_memo_until_the_station_manager_opens_it(int $workflowVersion, string $role): void
    {
        [$controller, , $station, $stationManager] = $this->stationControllerWithHierarchy();
        $controller->update(['station_id' => null]);
        $controllerRole = Role::findOrCreate($role);
        $controllerRole->syncPermissions(Role::findByName(UserRole::Station->value)->permissions);
        $controller->syncRoles($controllerRole);
        $memo = $this->submittedMemo($controller, $stationManager, $workflowVersion, 'LOGIN-STATION', now()->subDays(3), 'pending');
        $submittedAt = $memo->submitted_at;
        $status = $memo->status;
        $stepId = $memo->current_workflow_step_id;
        $contractor = Contractor::query()->create(['name' => 'Metro Services', 'is_active' => true]);
        $data = [
            'service_type' => SdmType::Cfs->value,
            'contractor_id' => $contractor->id,
            'incident_date' => now()->format('d-m-Y'),
            'incident_time' => '10:30',
            'staff_name' => 'Corrected Staff Name',
            'employee_number' => 'EMP-10',
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => [DeficiencyType::Other->value],
            'deficiency_remarks' => [DeficiencyType::Other->value => 'Corrected deficiency details'],
        ];

        $this->actingAs($controller)->withSession(['auth.station_id' => $station->id])
            ->get(route('sdm-memos.index'))
            ->assertOk()->assertSee(route('sdm-memos.show', $memo), false);
        $this->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertSee(route('sdm-memos.edit', $memo), false);
        $this->get(route('sdm-memos.edit', $memo))->assertOk();
        $this->post(route('sdm-memos.update', $memo), $data)
            ->assertSessionHasNoErrors()->assertRedirect();

        $memo->refresh();
        $this->assertSame('Corrected Staff Name', $memo->staff_name);
        $this->assertSame($station->id, $memo->station_id);
        $this->assertSame('LOGIN-STATION', $memo->serial_number);
        $this->assertSame($status, $memo->status);
        $this->assertTrue($submittedAt->equalTo($memo->submitted_at));
        $this->assertSame($stepId, $memo->current_workflow_step_id);
        $this->assertDatabaseHas('audit_logs', ['event' => 'memo.updated', 'actor_id' => $controller->id, 'auditable_id' => $memo->id]);

        $this->actingAs($stationManager)->get(route('sdm-memos.show', $memo))->assertOk();

        $this->actingAs($controller)->get(route('sdm-memos.index'))
            ->assertOk()->assertDontSee(route('sdm-memos.edit', $memo), false);
        $this->get(route('sdm-memos.edit', $memo))->assertForbidden();
        $this->post(route('sdm-memos.update', $memo), [...$data, 'staff_name' => 'Blocked edit'])->assertForbidden();
        $this->assertSame('Corrected Staff Name', $memo->refresh()->staff_name);
    }

    #[TestWith([1, 'sdm-memos.show'])]
    #[TestWith([2, 'sdm-memos.show'])]
    #[TestWith([1, 'sdm-memos.edit'])]
    #[TestWith([2, 'sdm-memos.edit'])]
    public function test_assigned_station_manager_opening_an_sdm_locks_station_controller_edits_and_is_audited_once(int $workflowVersion, string $openRoute): void
    {
        $this->travelTo(now()->startOfSecond());
        [$controller, , , $stationManager] = $this->stationControllerWithHierarchy();
        $memo = $this->submittedMemo($controller, $stationManager, $workflowVersion, 'OPEN-LOCK', now()->subDays(3), 'pending');

        $this->actingAs($controller)->get(route('sdm-memos.edit', $memo))->assertOk();
        $this->actingAs($stationManager)->get(route($openRoute, $memo))->assertOk();

        $openedAt = $memo->refresh()->station_manager_opened_at;
        $this->assertNotNull($openedAt);
        $this->assertTrue($openedAt->equalTo(now()));
        $audit = AuditLog::query()->where('event', 'memo.station_manager.opened')->sole();
        $this->assertSame($stationManager->id, $audit->actor_id);
        $this->assertSame($memo->id, $audit->auditable_id);
        $this->assertNull($audit->before_values['station_manager_opened_at']);
        $this->assertSame($openedAt->toIso8601String(), $audit->after_values['station_manager_opened_at']);

        $this->travel(1)->hours();
        $this->actingAs($stationManager)->get(route($openRoute, $memo))->assertOk();
        $this->assertTrue($memo->refresh()->station_manager_opened_at->equalTo($openedAt));
        $this->assertSame(1, AuditLog::query()->where('event', 'memo.station_manager.opened')->count());

        $this->actingAs($controller)->get(route('sdm-memos.index'))
            ->assertOk()
            ->assertSee(route('sdm-memos.show', $memo), false)
            ->assertDontSee(route('sdm-memos.edit', $memo), false);
        $this->actingAs($controller)->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertDontSee(route('sdm-memos.edit', $memo), false)
            ->assertDontSee('Change forwarded SM');
        $this->actingAs($controller)->get(route('sdm-memos.edit', $memo))->assertForbidden();
        $this->actingAs($controller)->post(route('sdm-memos.update', $memo), ['staff_name' => 'Stale form edit'])->assertForbidden();
        $this->actingAs($controller)->patch(route('sdm-memos.station-manager.update', $memo), [
            'station_manager_employee_number' => $stationManager->employee_number,
        ])->assertForbidden();
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.station_manager.reassigned']);
        $this->assertNull($memo->refresh()->staff_name);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_station_manager_lists_only_sdms_assigned_to_them(int $workflowVersion): void
    {
        [$controller, , $station, $stationManager] = $this->stationControllerWithHierarchy();
        $otherManager = User::factory()->create(['station_id' => $station->id]);
        $otherManager->assignRole(UserRole::StationManager->value);
        $assignedMemo = $this->submittedMemo($controller, $stationManager, $workflowVersion, 'ASSIGNED-SDM', now(), 'pending');
        $this->submittedMemo($controller, $otherManager, $workflowVersion, 'OTHER-MANAGER-SDM', now(), 'pending');
        $this->memo($controller, 'UNASSIGNED-SDM', MemoStatus::Submitted, now());
        $draft = $this->memo($stationManager, 'OWN-SM-DRAFT', MemoStatus::Draft, null);

        foreach ([[], ['status' => 'submitted_to_me'], ['station_id' => $station->id]] as $filters) {
            $this->actingAs($stationManager)->get(route('sdm-memos.index', $filters))
                ->assertOk()
                ->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->all() === [$assignedMemo->id]);
        }

        $this->get(route('sdm-memos.index', ['status' => 'drafts_own']))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->all() === [$draft->id]);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_other_viewers_and_the_station_manager_list_do_not_lock_station_controller_edits(int $workflowVersion): void
    {
        [$controller, , , $stationManager] = $this->stationControllerWithHierarchy();
        $memo = $this->submittedMemo($controller, $stationManager, $workflowVersion, 'STILL-UNOPENED', now(), 'pending');
        $otherManager = User::factory()->create();
        $otherManager->assignRole(UserRole::StationManager->value);

        $this->actingAs($controller)->get(route('sdm-memos.show', $memo))->assertOk();
        $this->actingAs($otherManager)->get(route('sdm-memos.show', $memo))->assertForbidden();
        $this->get(route('sdm-memos.staff-signature.download', $memo))->assertForbidden();
        $this->actingAs($stationManager)->get(route('sdm-memos.index'))->assertOk();

        $this->assertNull($memo->refresh()->station_manager_opened_at);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.station_manager.opened']);
        $this->actingAs($controller)->get(route('sdm-memos.edit', $memo))->assertOk();
    }

    public function test_drafts_page_lists_only_the_station_controllers_own_drafts_with_edit_and_delete_actions(): void
    {
        [$controller] = $this->stationControllerWithHierarchy();
        $otherController = User::factory()->create();
        $otherController->assignRole(UserRole::Station->value);
        $ownDraft = $this->memo($controller, 'OWN-DRAFT', MemoStatus::Draft, null);
        $ownDraft->deficiencies()->create(['type' => DeficiencyType::Other->value, 'remarks' => 'Draft details']);
        $submitted = $this->memo($controller, 'OWN-SUBMITTED', MemoStatus::Submitted, now());
        $otherDraft = $this->memo($otherController, 'OTHER-DRAFT', MemoStatus::Draft, null);

        $this->actingAs($controller)->get(route('sdm-memos.drafts'))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => collect($memos->items())->pluck('id')->all() === [$ownDraft->id])
            ->assertSee('Edit')
            ->assertSee(route('sdm-memos.edit', $ownDraft), false)
            ->assertSee(route('sdm-memos.destroy', $ownDraft), false)
            ->assertDontSee($submitted->serial_number)
            ->assertDontSee($otherDraft->serial_number);

        $this->actingAs($controller)->get(route('sdm-memos.edit', $ownDraft))->assertOk();
        $this->actingAs($controller)->get(route('sdm-memos.edit', $otherDraft))->assertForbidden();
    }

    public function test_station_controller_cannot_open_pages_outside_the_memo_portal_or_another_users_memo(): void
    {
        [$controller] = $this->stationControllerWithHierarchy();
        $otherController = User::factory()->create();
        $otherController->assignRole(UserRole::Station->value);
        $otherMemo = $this->memo($otherController, 'OTHER-SDM', MemoStatus::Submitted, now());

        foreach ([
            route('dashboard'),
            route('dashboard.chart-sdms'),
            route('dashboard.line-sdms'),
            route('users.create_any'),
        ] as $url) {
            $this->actingAs($controller)->get($url)->assertForbidden();
        }

        $this->actingAs($controller)->get(route('sdm-memos.show', $otherMemo))->assertForbidden();
        $this->actingAs($controller)->get(route('sdm-memos.create'))->assertOk();
        $this->actingAs($controller)->get(route('sdm-memos.index'))->assertOk();
        $this->actingAs($controller)->get(route('sdm-memos.drafts'))->assertOk();
    }

    public function test_station_controller_is_redirected_to_view_all_after_creating_and_submitting_an_sdm(): void
    {
        [$controller, , , $stationManager] = $this->stationControllerWithHierarchy();
        $contractor = Contractor::query()->create(['name' => 'Metro Services', 'is_active' => true]);

        $this->actingAs($controller)->post(route('sdm-memos.store-and-submit'), [
            'service_type' => SdmType::Cfs->value,
            'serial_number' => 'NEW-SC-SDM',
            'contractor_id' => $contractor->id,
            'incident_date' => '25-09-2026',
            'incident_time' => '10:15',
            'staff_name' => 'Outsourced Staff',
            'employee_number' => 'OUT-100',
            'station_manager_employee_number' => $stationManager->employee_number,
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => [DeficiencyType::Other->value],
            'deficiency_remarks' => [DeficiencyType::Other->value => 'Test deficiency'],
        ])->assertRedirect(route('sdm-memos.index'));

        $memo = ServiceDeficiencyMemo::query()->where('created_by', $controller->id)->sole();
        $this->assertModelExists($memo);
        $this->assertSame($stationManager->id, $memo->approvals()->where('role', WorkflowStage::StationManager->value)->value('assigned_to'));
        $this->assertDatabaseCount('reporting_relationships', 0);
    }

    public function test_legacy_station_controller_role_receives_the_same_restricted_portal(): void
    {
        [, , $station] = $this->stationControllerWithHierarchy();
        $legacyController = User::factory()->create(['station_id' => $station->id]);
        $legacyRole = Role::findOrCreate('station_controller');
        $legacyRole->syncPermissions(Role::findByName(UserRole::Station->value)->permissions);
        $legacyController->assignRole($legacyRole);

        $this->actingAs($legacyController)->get(route('sdm-memos.create'))
            ->assertOk()
            ->assertSee('data-station-controller-navigation', false);
        $this->actingAs($legacyController)->get(route('dashboard'))->assertForbidden();
    }

    /** @return array{User, Line, Station, User} */
    private function stationControllerWithHierarchy(): array
    {
        $line = Line::query()->create(['code' => 'RED', 'name' => 'Red Line', 'is_active' => true]);
        $station = Station::query()->create(['code' => 'RED-01', 'name' => 'Red Station', 'line_id' => $line->id, 'is_active' => true]);
        $controller = User::factory()->create(['station_id' => $station->id]);
        $controller->assignRole(UserRole::Station->value);
        $stationManager = User::factory()->create(['name' => 'Station Manager One', 'employee_number' => 'SM-100']);
        $stationManager->assignRole(UserRole::StationManager->value);
        $lineManager = User::factory()->create(['employee_number' => 'AM-100']);
        $lineManager->assignRole(UserRole::AssistantManager->value);
        $operationsManager = User::factory()->create();
        $operationsManager->assignRole(UserRole::ManagerOperations->value);
        $dgm = User::factory()->create();
        $dgm->assignRole(UserRole::DeputyGeneralManager->value);

        return [$controller, $line, $station, $stationManager];
    }

    private function memo(User $creator, string $serialNumber, MemoStatus $status, mixed $submittedAt): ServiceDeficiencyMemo
    {
        return ServiceDeficiencyMemo::query()->create([
            'service_type' => SdmType::Cfs->value,
            'serial_number' => $serialNumber,
            'station_id' => $creator->station_id ?? Station::query()->value('id'),
            'station_name' => 'Red Station',
            'line_name' => 'Red Line',
            'line_code' => 'RED',
            'status' => $status->value,
            'workflow_version' => 1,
            'current_stage' => $status === MemoStatus::Submitted ? WorkflowStage::StationManager->value : WorkflowStage::LineManager->value,
            'created_by' => $creator->id,
            'updated_by' => $creator->id,
            'submitted_at' => $submittedAt,
        ]);
    }

    private function submittedMemo(User $controller, User $stationManager, int $workflowVersion, string $serialNumber, mixed $submittedAt, string $decision): ServiceDeficiencyMemo
    {
        $memo = $this->memo($controller, $serialNumber, MemoStatus::Submitted, $submittedAt);

        if ($workflowVersion === 1) {
            $this->assignStationManager($memo, $stationManager, $decision);
        } else {
            $step = $memo->workflowSteps()->create([
                'round' => 1,
                'sequence' => 1,
                'stage' => WorkflowStepType::StationManager->value,
                'role' => UserRole::StationManager->value,
                'assigned_to' => $stationManager->id,
                'assigned_name' => $stationManager->name,
                'assigned_employee_number' => $stationManager->employee_number,
                'decision' => $decision,
            ]);
            $memo->update([
                'workflow_version' => 2,
                'status' => MemoStatus::AwaitingStationManager->value,
                'current_workflow_step_id' => $step->id,
            ]);
        }

        return $memo;
    }

    private function assignStationManager(ServiceDeficiencyMemo $memo, User $stationManager, string $decision): void
    {
        $memo->approvals()->create([
            'role' => WorkflowStage::StationManager->value,
            'sequence' => 1,
            'assigned_to' => $stationManager->id,
            'assigned_name' => $stationManager->name,
            'assigned_employee_number' => $stationManager->employee_number,
            'decision' => $decision,
        ]);
    }
}
