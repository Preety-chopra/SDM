<?php

namespace App\Enums;

enum WorkflowStepType: string
{
    case StationManager = 'station_manager_signoff';
    case LineReview = 'line_penalty_review';
    case AmCmcToScrutiny = 'am_cmc_to_scrutiny';
    case CmcAssignment = 'cmc_assignment';
    case CmcAssessment = 'cmc_assessment';
    case CmcVerification = 'cmc_verification';
    case AmCmcToDgm = 'am_cmc_to_dgm';
    case DgmApproval = 'dgm_cmc_approval';
    case DgmAftReview = 'dgm_aft_review';
    case DgmCmcToReview = 'dgm_cmc_to_review';

    public function label(): string
    {
        return match ($this) {
            self::StationManager => 'Station Manager (Line) review',
            self::LineReview => 'AM/Manager (Line) review',
            self::AmCmcToScrutiny => 'AM/Manager CMC – Initial Review',
            self::CmcAssignment => 'SM CMC – Review',
            self::CmcAssessment => 'CMC Staff – Review and Assessment',
            self::CmcVerification => 'SM CMC – Assessment Verification',
            self::AmCmcToDgm => 'AM/Manager CMC – Final Review',
            self::DgmApproval => 'Dy. HOD/CMC – Final Approval',
            self::DgmAftReview => 'Dy. HOD/AFT inspection report review',
            self::DgmCmcToReview => 'Dy. HOD/CMC forwarding inspection report to AM CMC',
        };
    }

    public function revertedLabel(): string
    {
        $label = match ($this) {
            self::StationManager => 'Station Manager (Line) – Review',
            self::LineReview => 'AM/Manager (Line) – Review',
            default => $this->label(),
        };

        return $label.' (Reverted)';
    }

    public function role(): UserRole
    {
        return match ($this) {
            self::StationManager => UserRole::StationManager,
            self::LineReview => UserRole::AssistantManager,
            self::AmCmcToScrutiny, self::AmCmcToDgm => UserRole::ManagerOperations,
            self::CmcAssignment, self::CmcVerification => UserRole::CmcTeamLead,
            self::CmcAssessment => UserRole::CmcStaff,
            self::DgmApproval, self::DgmCmcToReview => UserRole::DeputyGeneralManager,
            self::DgmAftReview => UserRole::DgmAft,
        };
    }

    /** @return list<self> */
    public static function generalRoute(): array
    {
        return [self::StationManager, self::LineReview, self::AmCmcToScrutiny, self::CmcAssignment,
            self::CmcAssessment, self::CmcVerification, self::AmCmcToDgm, self::DgmApproval];
    }

    /** @return list<self> */
    public static function aftRoute(): array
    {
        return [self::DgmAftReview, self::DgmCmcToReview, self::AmCmcToScrutiny, self::CmcAssignment,
            self::CmcAssessment, self::CmcVerification, self::AmCmcToDgm, self::DgmApproval];
    }

    /** @return list<self> */
    public static function cmcStaffRoute(): array
    {
        return [self::CmcAssessment, self::CmcVerification, self::AmCmcToDgm, self::DgmApproval];
    }
}
