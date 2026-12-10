<?php

namespace App\Services;

use App\Contracts\Repositories\LineManagerDashboardRepositoryInterface;
use App\Contracts\Repositories\StationControllerDashboardRepositoryInterface;
use App\Contracts\Repositories\StationManagerDashboardRepositoryInterface;
use App\Contracts\Repositories\WorkflowRoleDashboardRepositoryInterface;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\StationManagerDashboardStatus;
use App\Enums\UserRole;
use App\Models\Line;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use Carbon\CarbonInterface;

final class DashboardSdmChartService
{
    public function __construct(
        private StationControllerDashboardRepositoryInterface $stations,
        private StationManagerDashboardRepositoryInterface $stationManagers,
        private LineManagerDashboardRepositoryInterface $lineManagers,
        private WorkflowRoleDashboardRepositoryInterface $workflow,
    ) {}

    /** @return array<string, mixed> */
    public function for(User $user, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType = null, ?MemoStatus $status = null, ?StationManagerDashboardStatus $stationManagerStatus = null, ?string $serialNumber = null, ?string $aging = null): array
    {
        $canView = $user->can('viewAny', ServiceDeficiencyMemo::class);
        $role = collect([UserRole::ManagerOperations, UserRole::CmcTeamLead, UserRole::CmcStaff, UserRole::DeputyGeneralManager])
            ->first(fn (UserRole $role): bool => $user->hasRole($role));
        $rows = match (true) {
            ! $canView => collect(),
            $user->isStationController() => $this->stations->stationTypeCounts($user, $from, $to, $serviceType, $status, $serialNumber, $aging),
            $user->hasRole(UserRole::StationManager) => $this->stationManagers->stationTypeCounts($user, $from, $to, $serviceType, $stationManagerStatus, $serialNumber),
            $user->hasRole(UserRole::AssistantManager) => $this->lineManagers->stationTypeCounts($user, $from, $to, $serviceType, $status, $serialNumber),
            $role !== null => $this->workflow->stationTypeCounts($user, $role, $from, $to, $serviceType, $status, $serialNumber),
            default => $this->workflow->overviewStationTypeCounts($user, $from, $to, $serviceType, $status, $serialNumber),
        };
        $services = $serviceType ? [$serviceType] : SdmType::cases();
        $counts = $rows->mapWithKeys(fn (object $row): array => [$row->station_id.'|'.$row->service_type => (int) $row->aggregate]);

        return [
            'restricted' => ! $canView,
            'services' => array_map(fn (SdmType $type): array => ['label' => $type->code(), 'service_type' => $type->value], $services),
            'lines' => $this->workflow->activeLinesWithStations()->map(function (Line $line) use ($services, $counts): array {
                $stations = $line->stations->map(fn (Station $station): array => [
                    'id' => $station->id, 'label' => $station->name,
                    'counts' => array_map(fn (SdmType $type): int => $counts[$station->id.'|'.$type->value] ?? 0, $services),
                ])->all();

                return [
                    'id' => $line->id, 'label' => $line->code,
                    'counts' => array_map(fn (int $index): int => array_sum(array_column(array_column($stations, 'counts'), $index)), array_keys($services)),
                    'stations' => $stations,
                ];
            })->all(),
        ];
    }
}
