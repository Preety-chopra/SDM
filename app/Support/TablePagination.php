<?php

namespace App\Support;

final readonly class TablePagination
{
    public const OPTIONS = [10, 25, 50, 100];

    public int $perPage;

    public function __construct(mixed $perPage = null)
    {
        $value = is_scalar($perPage) ? filter_var($perPage, FILTER_VALIDATE_INT) : false;
        $this->perPage = in_array($value, self::OPTIONS, true) ? $value : 10;
    }
}
