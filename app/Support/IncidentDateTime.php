<?php

namespace App\Support;

use DateTimeInterface;

final class IncidentDateTime
{
    public static function format(?DateTimeInterface $date, ?string $time, string $dateFormat = 'd M Y'): ?string
    {
        return collect([
            $date?->format($dateFormat),
            filled($time) ? substr($time, 0, 5) : null,
        ])->filter()->implode(' ') ?: null;
    }
}
