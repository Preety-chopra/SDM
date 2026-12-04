<?php

namespace App\Enums;

enum StaffAction: string
{
    case Warning = 'warning';
    case FinalWarning1 = 'final_warning_1';
    case FinalWarning2 = 'final_warning_2';
    case FinalWarning3 = 'final_warning_3';
    case Recall = 'recall';

    public const FINAL_WARNINGS = ['final_warning', 'final_warning_1', 'final_warning_2', 'final_warning_3'];

    public function label(): string
    {
        return match ($this) {
            self::Warning => 'Warning',
            self::FinalWarning1 => 'Final Warning 1',
            self::FinalWarning2 => 'Final Warning 2',
            self::FinalWarning3 => 'Final Warning 3',
            self::Recall => 'Recall',
        };
    }
}
