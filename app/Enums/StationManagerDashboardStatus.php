<?php

namespace App\Enums;

enum StationManagerDashboardStatus: string
{
    case SubmittedBySc = 'submitted_by_sc';
    case PendingAtCurrentUser = 'pending_at_current_user';
    case ForwardedToAm = 'forwarded_to_am';
    case CancelledByAm = 'cancelled_by_am';
    case ProcessedByAm = 'processed_by_am';
    case ReturnedByAm = 'returned_by_am';

    public function label(): string
    {
        return match ($this) {
            self::SubmittedBySc => 'Submitted By SC',
            self::PendingAtCurrentUser => 'Pending at the current user level',
            self::ForwardedToAm => 'Forwarded to AM/Manager (Line)',
            self::CancelledByAm => 'Cancelled by AM/Manager (Line)',
            self::ProcessedByAm => 'Processed By AM/Manager (Line)',
            self::ReturnedByAm => 'Returned By AM/Manager (Line)',
        };
    }
}
