<?php

namespace App\Contracts\Repositories;

use App\Models\Contractor;
use App\Models\RecallLetter;
use App\Models\ServiceContract;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface RecallLetterRepositoryInterface
{
    public function pendingAgencies(array $filters): Collection;

    public function pendingQueue(array $filters): Collection;

    public function history(): LengthAwarePaginator;

    public function lockAgency(int $id): Contractor;

    public function pendingMemos(ServiceContract $contract, array $filters, bool $lock = false): Collection;

    public function nextSequence(ServiceContract $contract): int;

    public function numberExists(int $agencyId, string $number, ?int $except = null): bool;

    public function create(array $attributes, array $memoIds): RecallLetter;

    public function lockLetter(int $id): RecallLetter;

    public function update(RecallLetter $letter, array $attributes): void;
}
