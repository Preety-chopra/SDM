<?php

namespace App\Enums;

enum StationControllerMemoStatus: string
{
    case Pending = 'pending';
    case ProcessedBySm = 'processed_by_sm';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::ProcessedBySm => 'Processed by SM',
        };
    }
}
