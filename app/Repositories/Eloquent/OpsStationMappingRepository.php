<?php

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\OpsStationMappingRepositoryInterface;
use App\Models\OpsStationMapping;
use App\Models\Station;
use Illuminate\Database\Eloquent\Collection;

final class OpsStationMappingRepository implements OpsStationMappingRepositoryInterface
{
    public function findByNormalizedName(string $name): ?OpsStationMapping
    {
        $matches = OpsStationMapping::query()
            ->with(['station', 'lineStations.metroLine', 'lineStations.lineSection'])
            ->where('normalized_name', $name)->limit(2)->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    public function lockForImport(): Collection
    {
        return OpsStationMapping::query()->with('lineStations')->orderBy('id')->lockForUpdate()->get();
    }

    public function stationsForImport(): Collection
    {
        return Station::query()->with(['metroLine', 'lineSection'])->orderBy('id')->lockForUpdate()->get();
    }

    public function saveImported(OpsStationMapping $mapping, array $lineChoices): void
    {
        $mapping->save();
        if ($lineChoices !== [] || ($mapping->relationLoaded('lineStations') && $mapping->lineStations->isNotEmpty())) {
            $mapping->lineStations()->sync($lineChoices);
        }
    }
}
