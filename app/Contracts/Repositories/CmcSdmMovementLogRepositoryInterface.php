<?php

namespace App\Contracts\Repositories;

use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

interface CmcSdmMovementLogRepositoryInterface
{
    /** @return LazyCollection<int, ServiceDeficiencyMemo> */
    public function memosFor(User $user, ?SdmType $serviceType, ?MemoStatus $status, ?string $serialNumber): LazyCollection;

    /** @param list<int> $ids
     * @return Collection<int, User>
     */
    public function recipients(array $ids): Collection;
}
