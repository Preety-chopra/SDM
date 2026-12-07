<?php

namespace Database\Factories;

use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ServiceDeficiencyMemo> */
class ServiceDeficiencyMemoFactory extends Factory
{
    public function definition(): array
    {
        return [
            'station_id' => fn () => Station::query()->create([
                'code' => fake()->unique()->bothify('ST-#####'), 'name' => 'Summary test station', 'is_active' => true,
            ])->id,
            'service_type' => SdmType::Ticketing,
            'status' => MemoStatus::AwaitingStationManager,
            'workflow_version' => 2,
            'submitted_at' => now(),
        ];
    }
}
