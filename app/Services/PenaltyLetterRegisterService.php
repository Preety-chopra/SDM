<?php

namespace App\Services;

use App\Contracts\Repositories\PenaltyLetterRegisterRepositoryInterface;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use App\Support\PenaltyLetterRegister;
use Generator;
use Illuminate\Pagination\LengthAwarePaginator;

final class PenaltyLetterRegisterService
{
    public function __construct(private PenaltyLetterRegisterRepositoryInterface $register, private AuditService $audit) {}

    public function listing(array $criteria, User $actor): array
    {
        $rows = $this->page(PenaltyLetterRegister::searchCriteria($criteria));
        $this->recordAccess($actor, 'viewed', $criteria, $rows->count(), array_keys(PenaltyLetterRegister::COLUMNS));

        return [
            'tab' => $criteria['tab'], 'direction' => $criteria['direction'], 'filters' => $criteria['filters'],
            'contractors' => $this->register->contractors(), 'contractorId' => $criteria['contractor_id'],
            'columns' => PenaltyLetterRegister::COLUMNS, 'selected' => $criteria['columns'], 'rows' => $rows,
        ];
    }

    private function page(array $criteria): LengthAwarePaginator
    {
        $perPage = $criteria['per_page'];
        $page = $criteria['page'];
        $offset = ($page - 1) * $perPage;
        if ($criteria['filters'] === []) {
            $memos = $this->register->page($criteria);
            $memos->setCollection($memos->getCollection()->map(
                fn (ServiceDeficiencyMemo $memo, int $index) => PenaltyLetterRegister::row($memo, $offset + $index + 1)
            ));

            return $memos;
        }

        // Some filters search formatted or encrypted values. Keep only the requested page in memory.
        $items = [];
        $total = 0;
        foreach ($this->filteredRows($criteria, true) as $row) {
            if ($total >= $offset && count($items) < $perPage) {
                $items[] = $row;
            }
            $total++;
        }

        return new LengthAwarePaginator($items, $total, $perPage, $page);
    }

    public function report(array $criteria, User $actor, string $event): array
    {
        $columns = array_intersect_key(PenaltyLetterRegister::COLUMNS, array_flip($criteria['columns']));
        $keys = array_keys($columns);
        $rows = [];
        foreach ($this->filteredRows(PenaltyLetterRegister::searchCriteria($criteria), isset($columns['aadhaar'])) as $row) {
            $rows[] = array_map(fn (string $key) => $row[$key], $keys);
        }
        $this->recordAccess($actor, $event, $criteria, count($rows), $keys);

        return [
            'title' => 'Penalty letters · '.ucfirst($criteria['tab']).' SDMs',
            'scope' => 'All matching SDMs',
            'columns' => array_values($columns),
            'types' => array_map(fn (string $key) => PenaltyLetterRegister::TYPES[$key] ?? 'text', $keys),
            'rows' => $rows,
        ];
    }

    private function filteredRows(array $criteria, bool $includeAadhaar): Generator
    {
        $filters = $criteria['filters'];
        $requestedSequence = (int) ($filters['sequence'] ?? 0);
        unset($filters['sequence']);
        $sequence = 1;
        foreach ($this->register->memos($criteria, $includeAadhaar || isset($filters['aadhaar'])) as $memo) {
            $row = PenaltyLetterRegister::row($memo, $sequence);
            if (! PenaltyLetterRegister::matches($row, $filters)) {
                continue;
            }
            if (! $requestedSequence || $requestedSequence === $sequence) {
                yield $row;
            }
            if ($sequence === $requestedSequence) {
                break;
            }
            $sequence++;
        }
    }

    private function recordAccess(User $actor, string $event, array $criteria, int $count, array $columns): void
    {
        $this->audit->record($actor, $actor, 'penalty_letters.'.$event, after: [
            'tab' => $criteria['tab'], 'contractor_id' => $criteria['contractor_id'],
            'row_count' => $count, 'columns' => $columns,
        ]);
    }
}
