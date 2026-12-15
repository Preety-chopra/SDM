<?php

namespace App\Support;

final class LineCode
{
    public static function display(?string $code): ?string
    {
        return preg_match('/^[0-9]/', $code ?? '') === 1 ? 'L-'.$code : $code;
    }
}
