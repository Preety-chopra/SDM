<?php

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\CmcSdmSummaryRepositoryInterface;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\ServiceDeficiencyMemo;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;

final class CmcSdmSummaryRepository implements CmcSdmSummaryRepositoryInterface
{
    public function counts(array $months, ?array $types = null): Collection
    {
        $connection = ServiceDeficiencyMemo::query()->getConnection();
        $period = $connection->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', service_deficiency_memos.submitted_at)"
            : "DATE_FORMAT(service_deficiency_memos.submitted_at, '%Y-%m')";

        $memos = ServiceDeficiencyMemo::query()
            ->select(['service_deficiency_memos.service_type', 'service_deficiency_memos.status',
                'service_deficiency_memos.workflow_version', 'service_deficiency_memos.current_stage',
                'summary_step.stage as current_step'])
            ->selectRaw("{$period} as period")
            ->leftJoin('memo_workflow_steps as summary_step', fn (JoinClause $join) => $join
                ->on('summary_step.id', '=', 'service_deficiency_memos.current_workflow_step_id')
                ->on('summary_step.memo_id', '=', 'service_deficiency_memos.id'))
            ->where('service_deficiency_memos.status', '!=', MemoStatus::Draft->value)
            ->whereIn('service_deficiency_memos.service_type', array_column($types ?? SdmType::cases(), 'value'))
            ->where(function (Builder $query) use ($months): void {
                foreach ($months as $month) {
                    $from = CarbonImmutable::createFromFormat('!Y-m', $month);
                    $query->orWhere(fn (Builder $query) => $query
                        ->where('service_deficiency_memos.submitted_at', '>=', $from)
                        ->where('service_deficiency_memos.submitted_at', '<', $from->addMonth()));
                }
            })
            ->withExists([
                'workflowSteps as dgm_workflow_acted' => fn (Builder $query) => $query
                    ->whereIn('stage', [WorkflowStepType::DgmApproval->value, WorkflowStepType::DgmCmcToReview->value])
                    ->whereIn('decision', ['forwarded', 'approved', 'returned', 'cancelled', 'rejected'])
                    ->whereNotNull('acted_at'),
                'approvals as dgm_legacy_acted' => fn (Builder $query) => $query
                    ->where('role', WorkflowStage::DeputyGeneralManager->value)
                    ->whereIn('decision', ['approved', 'rejected', 'returned', 'cancelled', 'forwarded'])
                    ->whereNotNull('acted_at'),
            ]);

        // Classify once per memo. EXISTS prevents repeated review rounds from multiplying counts.
        $cases = ['WHEN dgm_workflow_acted OR dgm_legacy_acted THEN ?'];
        $bindings = ['processed'];
        $cases[] = 'WHEN status = ? THEN ?';
        array_push($bindings, MemoStatus::Cancelled->value, 'excluded_cancelled');
        foreach (WorkflowStepType::cases() as $stage) {
            $cases[] = 'WHEN workflow_version >= 2 AND current_step = ? THEN ?';
            array_push($bindings, $stage->value, $this->bucket($stage));
        }
        foreach (WorkflowStage::cases() as $stage) {
            $cases[] = 'WHEN workflow_version < 2 AND current_stage = ? THEN ?';
            array_push($bindings, $stage->value, match ($stage) {
                WorkflowStage::StationManager => 'station_manager',
                WorkflowStage::LineManager => 'line_manager',
                WorkflowStage::OperationsManager => 'cmc_manager',
                WorkflowStage::DeputyGeneralManager => 'dgm_cmc',
            });
        }
        // Older records can have a status without a current-step pointer.
        foreach ([
            MemoStatus::Submitted->value => 'station_manager',
            MemoStatus::AwaitingStationManager->value => 'station_manager',
            MemoStatus::LineReview->value => 'line_manager',
            MemoStatus::AmCmcReview->value => 'cmc_manager',
            MemoStatus::CmcAssignment->value => 'cmc_sm',
            MemoStatus::CmcScrutiny->value => 'cmc_staff',
            MemoStatus::DgmApproval->value => 'dgm_cmc',
            MemoStatus::DgmCmcReview->value => 'dgm_cmc',
            MemoStatus::DgmAftReview->value => 'dgm_aft',
        ] as $status => $bucket) {
            $cases[] = 'WHEN status = ? THEN ?';
            array_push($bindings, $status, $bucket);
        }

        $classified = $connection->query()->fromSub($memos->toBase(), 'memos')
            ->select(['period', 'service_type'])
            ->selectRaw('CASE '.implode(' ', $cases).' ELSE ? END as bucket', [...$bindings, 'unclassified']);

        return $connection->query()->fromSub($classified, 'classified')
            ->select(['period', 'service_type', 'bucket'])
            ->selectRaw('COUNT(*) as aggregate')
            ->groupBy('period', 'service_type', 'bucket')
            ->orderBy('period')->orderBy('service_type')->orderBy('bucket')->get();
    }

    private function bucket(WorkflowStepType $stage): string
    {
        return match ($stage) {
            WorkflowStepType::StationManager => 'station_manager',
            WorkflowStepType::LineReview => 'line_manager',
            WorkflowStepType::AmCmcToScrutiny, WorkflowStepType::AmCmcToDgm => 'cmc_manager',
            WorkflowStepType::CmcAssignment, WorkflowStepType::CmcVerification => 'cmc_sm',
            WorkflowStepType::CmcAssessment => 'cmc_staff',
            WorkflowStepType::DgmApproval, WorkflowStepType::DgmCmcToReview => 'dgm_cmc',
            WorkflowStepType::DgmAftReview => 'dgm_aft',
        };
    }
}
