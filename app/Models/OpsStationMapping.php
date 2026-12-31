<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['ops_id', 'ops_name', 'normalized_name', 'ops_line', 'station_id', 'status', 'reason', 'candidates'])]
class OpsStationMapping extends Model
{
    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }

    public function lineStations(): BelongsToMany
    {
        return $this->belongsToMany(Station::class, 'ops_station_line_choices', 'mapping_id', 'station_id')
            ->withPivot(['line_code', 'station_name'])->orderByPivot('line_code')->orderBy('stations.id');
    }

    protected function casts(): array
    {
        return ['ops_id' => 'integer', 'station_id' => 'integer'];
    }
}
