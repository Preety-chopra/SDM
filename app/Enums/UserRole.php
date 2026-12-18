<?php

namespace App\Enums;

enum UserRole: string
{
    case Administrator = 'administrator';
    case Station = 'station';
    case StationManager = 'station_manager';
    case AssistantManager = 'assistant_manager';
    case ManagerOperations = 'manager_operations';
    case CmcTeamLead = 'cmc_team_lead';
    case CmcStaff = 'cmc_staff';
    case DeputyGeneralManager = 'deputy_general_manager';
    case Aft = 'aft';
    case DgmAft = 'dgm_aft';

    public function label(): string
    {
        return match ($this) {
            self::Administrator => 'Administrator',
            self::Station => 'Station',
            self::StationManager => 'Station Manager',
            self::AssistantManager => 'Manager/Assistant Manager (O)-Line',
            self::ManagerOperations => 'AM/AM/Manager CMC',
            self::CmcTeamLead => 'CMC SM',
            self::CmcStaff => 'CMC Staff',
            self::DeputyGeneralManager => 'Dy. HOD/CMC',
            self::Aft => 'AFT (Anti Fraud Team)',
            self::DgmAft => 'Dy. HOD/AFT',
        };
    }

    public function pluralLabel(): string
    {
        return match ($this) {
            self::Administrator => 'Administrators',
            self::Station => 'Station Users',
            self::StationManager => 'Station Managers',
            self::AssistantManager => 'Managers/Assistant Managers (O)-Line',
            self::ManagerOperations => 'AM/AM/Manager CMC Users',
            self::CmcTeamLead => 'CMC SMs',
            self::CmcStaff => 'CMC Staff Users',
            self::DeputyGeneralManager => 'DGM/O Users',
            self::Aft => 'AFT Users',
            self::DgmAft => 'Dy. HOD/AFT Users',
        };
    }

    public function requiresStation(): bool
    {
        return $this === self::Station;
    }

    /** @return list<self> */
    public static function cmcReviewers(): array
    {
        return [self::CmcTeamLead, self::ManagerOperations, self::DeputyGeneralManager];
    }

    /** @return list<self> */
    public static function cmcRoles(): array
    {
        return [self::CmcStaff, ...self::cmcReviewers()];
    }

    public function requiresEmployeeNumber(): bool
    {
        return in_array($this, [self::StationManager, self::AssistantManager, self::ManagerOperations, self::CmcTeamLead, self::CmcStaff, self::DeputyGeneralManager, self::Aft, self::DgmAft], true);
    }

    public function isManaged(): bool
    {
        return $this !== self::Administrator;
    }

    /** @return list<self> */
    public static function managed(): array
    {
        return array_values(array_filter(self::cases(), fn (self $role): bool => $role->isManaged()));
    }

    /** @return list<string> */
    public static function managedValues(): array
    {
        return array_map(fn (self $role): string => $role->value, self::managed());
    }

    public static function managedFrom(string $value): self
    {
        $role = self::tryFrom($value);

        abort_unless($role?->isManaged(), 404);

        return $role;
    }
}
