<?php

namespace App\Contracts\Repositories;

use App\Enums\SdmType;
use Illuminate\Support\Collection;

interface CmcSdmSummaryRepositoryInterface
{
    /** @param list<string> $months
     * @param  list<SdmType>|null  $types
     * @return Collection<int, object>
     */
    public function counts(array $months, ?array $types = null): Collection;
}
