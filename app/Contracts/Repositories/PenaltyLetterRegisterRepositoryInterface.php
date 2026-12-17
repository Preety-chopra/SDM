<?php

namespace App\Contracts\Repositories;

use App\Models\Contractor;
use App\Models\ServiceDeficiencyMemo;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

interface PenaltyLetterRegisterRepositoryInterface
{
    /** @return Collection<int, Contractor> */
    public function contractors(): Collection;

    /** @return LengthAwarePaginator<int, ServiceDeficiencyMemo> */
    public function page(array $criteria): LengthAwarePaginator;

    /** @return LazyCollection<int, ServiceDeficiencyMemo> */
    public function memos(array $criteria, bool $includeAadhaar): LazyCollection;
}
