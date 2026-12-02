<?php

namespace App\Support;

final class WholeRupees
{
    public static function format(int|float|string|null $amount, bool $grouped = true): ?string
    {
        return $amount === null ? null : number_format((float) $amount, 0, '.', $grouped ? ',' : '');
    }
}
