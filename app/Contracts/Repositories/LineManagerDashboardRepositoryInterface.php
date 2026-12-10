<?php

namespace App\Contracts\Repositories;

use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

interface LineManagerDashboardRepositoryInterface
{
    /** @return Collection<int, object{station_id: int|null, service_type: string, aggregate: int|string}> */
    public function stationTypeCounts(User $manager, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?MemoStatus $status, ?string $serialNumber = null): Collection;

    /** @return array{total: int, pending: int, forwarded: int, cancelled: int} */
    public function summary(User $manager, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?MemoStatus $status): array;

    /** @return Collection<int, object{line_code: string|null, color: string, aggregate: int|string}> */
    public function lineCounts(User $manager, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?MemoStatus $status): Collection;

    /** @return Collection<int, object{service_type: string, aggregate: int|string}> */
    public function serviceCounts(User $manager, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?MemoStatus $status): Collection;

    /** @return Collection<int, object{period: string, service_type: string, aggregate: int|string}> */
    public function monthlyTrend(User $manager, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?MemoStatus $status): Collection;

    /** @return Collection<int, ServiceDeficiencyMemo> */
    public function recentMemos(User $manager, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?MemoStatus $status, int $limit = 10, ?string $serialNumber = null): Collection;

    /** @return Collection<int, ServiceDeficiencyMemo> */
    public function pendingMemos(User $manager): Collection;

    /** @return Collection<int, ServiceDeficiencyMemo> */
    public function memosForLine(User $manager, string $lineCode, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?MemoStatus $status, int $limit, ?string $serialNumber = null): Collection;
}
