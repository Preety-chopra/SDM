<?php

namespace App\Contracts\Repositories;

use App\Models\OpsStationMapping;
use Illuminate\Database\Eloquent\Collection;

interface OpsStationMappingRepositoryInterface
{
    public function findByNormalizedName(string $name): ?OpsStationMapping;

    public function lockForImport(): Collection;

    public function stationsForImport(): Collection;

    public function saveImported(OpsStationMapping $mapping, array $lineChoices): void;
}
