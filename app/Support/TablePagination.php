<?php

namespace App\Support;

final readonly class TablePagination
{
    public const OPTIONS = [10, 15, 20, 25, 30];

    public int $perPage;

    public function __construct(mixed $perPage = null, public bool $selectable = true)
    {
        $value = is_scalar($perPage) ? filter_var($perPage, FILTER_VALIDATE_INT) : false;
        $this->perPage = $this->selectable && in_array($value, self::OPTIONS, true) ? $value : 10;
    }
}
