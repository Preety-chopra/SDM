<?php

namespace App\Support;

final class OpsStationName
{
    public static function normalize(string $name): string
    {
        // Line suffixes and punctuation identify distinct OPS stations and must survive.
        return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $name) ?? $name));
    }
}
