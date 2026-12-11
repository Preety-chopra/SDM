<?php

namespace App\Support;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final readonly class TableDateSorting
{
    public ?string $column;

    public string $direction;

    public function __construct(mixed $column = null, mixed $direction = null)
    {
        $valid = is_string($column) && in_array($direction, ['asc', 'desc'], true);
        $this->column = $valid ? $column : null;
        $this->direction = $valid ? $direction : 'asc';
    }

    /** @param list<string> $columns */
    public function apply(Builder $query, array $columns): void
    {
        if (! in_array($this->column, $columns, true)) {
            return;
        }

        $column = $query->getModel()->qualifyColumn($this->column);
        $wrapped = $query->getQuery()->getGrammar()->wrap($column);
        $query->reorder()->orderByRaw($wrapped.' IS NULL')
            ->orderBy($column, $this->direction)
            ->orderBy($query->getModel()->getQualifiedKeyName(), $this->direction);
    }

    public function workingRecordRows(Collection $rows): Collection
    {
        if ($this->column !== 'incident_date') {
            return $rows;
        }

        return $rows->sort(function (array $a, array $b): int {
            $left = $a['date'] instanceof DateTimeInterface ? $a['date']->getTimestamp() : null;
            $right = $b['date'] instanceof DateTimeInterface ? $b['date']->getTimestamp() : null;

            return $left === null ? ($right === null ? 0 : 1)
                : ($right === null ? -1 : ($left <=> $right) * ($this->direction === 'desc' ? -1 : 1));
        })->values();
    }
}
