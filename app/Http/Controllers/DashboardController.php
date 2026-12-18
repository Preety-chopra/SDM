<?php

namespace App\Http\Controllers;

use App\Enums\UserPermission;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Http\Requests\DashboardRequest;
use App\Models\AftCashCheckReport;
use App\Models\ServiceDeficiencyMemo;
use App\Services\AftCashCheckReportService;
use App\Services\CmcSdmMovementLogService;
use App\Services\CmcSdmSummaryService;
use App\Services\DashboardSdmChartService;
use App\Services\LineManagerDashboardService;
use App\Services\RoleService;
use App\Services\ServiceDeficiencyMemoService;
use App\Services\StationControllerDashboardService;
use App\Services\StationManagerDashboardService;
use App\Services\UserService;
use App\Services\WorkflowRoleDashboardService;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct(
        private UserService $users,
        private RoleService $roles,
        private ServiceDeficiencyMemoService $memos,
        private StationControllerDashboardService $stationControllerDashboard,
        private StationManagerDashboardService $stationManagerDashboard,
        private LineManagerDashboardService $lineManagerDashboard,
        private WorkflowRoleDashboardService $workflowRoleDashboard,
        private CmcSdmSummaryService $cmcSdmSummary,
        private CmcSdmMovementLogService $cmcSdmMovementLog,
        private AftCashCheckReportService $cashChecks,
        private DashboardSdmChartService $sdmCharts,
    ) {}

    public function __invoke(DashboardRequest $request): View
    {
        $sdmChart = $request->user()->hasAnyRole([UserRole::Aft, UserRole::DgmAft]) ? null : $this->sdmCharts->for(
            $request->user(), $request->dateFrom(), $request->dateTo(),
            $request->serviceType(), $request->status(), $request->stationManagerStatus(),
            $request->validated('serial_number'),
        );
        $sdmChartFilters = [
            'date_from' => $request->dateFrom()->toDateString(),
            'date_to' => $request->dateTo()->toDateString(),
            'service_type' => $request->serviceType()?->value ?? '',
            'status' => $request->validated('status', ''),
            'serial_number' => $request->validated('serial_number', ''),
            'aging' => $request->aging() ?? '',
        ];

        if ($request->user()->hasRole(UserRole::DgmAft)) {
            Gate::authorize('viewAny', AftCashCheckReport::class);

            return view('aft-cash-check-reports.index', [
                'title' => 'Dy. HOD/AFT Dashboard',
                'reports' => $this->cashChecks->paginateFor($request->user(), pending: true),
                'pending' => true,
                'sdmChart' => $sdmChart,
                'sdmChartFilters' => $sdmChartFilters,
            ]);
        }

        $canManageUsers = $request->user()->can(UserPermission::ViewUsers->value);
        $canUseMemos = $request->user()->can('viewAny', ServiceDeficiencyMemo::class);

        $roles = $canManageUsers ? $this->roles->managedRoles() : collect();
        $isAdministrator = $request->user()->hasRole(UserRole::Administrator->value);
        $isStationController = $request->user()->getRoleNames()->contains(
            fn (string $role): bool => in_array($role, [UserRole::Station->value, 'station_controller'], true),
        );
        $isStationManager = $request->user()->hasRole(UserRole::StationManager->value);
        $isLineManager = $request->user()->hasRole(UserRole::AssistantManager->value);
        $workflowDashboardRole = collect([
            UserRole::ManagerOperations,
            UserRole::CmcTeamLead,
            UserRole::CmcStaff,
            UserRole::DeputyGeneralManager,
        ])->first(fn (UserRole $role): bool => $request->user()->hasRole($role->value));

        return view('dashboard', [
            'cmcSdmMovementLog' => $request->user()->hasAnyRole([UserRole::CmcStaff, UserRole::CmcTeamLead, UserRole::ManagerOperations])
                ? $this->cmcSdmMovementLog->for(
                    $request->user(), $request->dateFrom(), $request->dateTo(),
                    $request->serviceType(), $request->status(), $request->validated('serial_number'),
                    $request->validated('log_sort', 'received_at'), $request->validated('log_direction', 'desc'),
                ) : null,
            'sdmChart' => $sdmChart,
            'sdmChartFilters' => $sdmChartFilters,
            'cmcSdmSummary' => $request->user()->hasAnyRole(UserRole::cmcRoles())
                ? $this->cmcSdmSummary->forMonths($request->summaryMonths(), $request->summaryTypes()) : null,
            'canManageUsers' => $canManageUsers,
            'roles' => $roles,
            'roleCounts' => $canManageUsers ? $this->users->managedRoleCounts($roles->pluck('name')->all()) : [],
            'canUseMemos' => $canUseMemos,
            'pendingMemoStages' => $isAdministrator ? $this->memos->pendingByStage(serialNumber: $request->validated('serial_number')) : [],
            'workflowStages' => $isAdministrator ? WorkflowStage::cases() : [],
            'pendingWorkflowSteps' => $isAdministrator ? $this->memos->pendingByWorkflowStep(serialNumber: $request->validated('serial_number')) : [],
            'workflowStepTypes' => $isAdministrator ? WorkflowStepType::cases() : [],
            'isStationController' => $isStationController,
            'isStationManager' => $isStationManager,
            'isLineManager' => $isLineManager,
            'isWorkflowDashboardUser' => $workflowDashboardRole !== null,
            'stationControllerDashboard' => $isStationController
                ? $this->stationControllerDashboard->for(
                    $request->user(),
                    $request->dateFrom(),
                    $request->dateTo(),
                    $request->serviceType(),
                    $request->status(),
                    $request->aging(),
                )
                : null,
            'stationManagerDashboard' => $isStationManager
                ? $this->stationManagerDashboard->for(
                    $request->user(),
                    $request->dateFrom(),
                    $request->dateTo(),
                    $request->serviceType(),
                    $request->stationManagerStatus(),
                    $request->validated('serial_number'),
                )
                : null,
            'lineManagerDashboard' => $isLineManager
                ? $this->lineManagerDashboard->for(
                    $request->user(),
                    $request->dateFrom(),
                    $request->dateTo(),
                    $request->serviceType(),
                    $request->status(),
                    $request->validated('serial_number'),
                )
                : null,
            'workflowRoleDashboard' => $workflowDashboardRole
                ? $this->workflowRoleDashboard->for(
                    $request->user(),
                    $workflowDashboardRole,
                    $request->dateFrom(),
                    $request->dateTo(),
                    $request->serviceType(),
                    $request->status(),
                    $request->validated('serial_number'),
                )
                : null,
        ]);
    }
}
