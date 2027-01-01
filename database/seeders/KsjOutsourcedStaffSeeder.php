<?php

namespace Database\Seeders;

use App\Services\ContractorOutsourcedStaffSeedService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class KsjOutsourcedStaffSeeder extends Seeder
{
    public function run(ContractorOutsourcedStaffSeedService $staff): void
    {
        $disk = Storage::disk('local');
        $path = 'seed-data/contractor-staff/'.ContractorOutsourcedStaffSeedService::KSJ_WORKBOOK;
        if (! $disk->exists($path)) {
            throw new RuntimeException("Upload the private KSJ workbook to storage/app/private/{$path} before running KsjOutsourcedStaffSeeder.");
        }

        $result = $staff->seed([$disk->path($path)]);

        foreach ($result['warnings'] as $warning) {
            $this->command?->warn($warning);
        }
        $this->command?->info("KSJ outsourced staff: {$result['created']} created; {$result['skipped']} skipped; {$result['conflicts']} conflicts; {$result['invalid_aadhaar']} invalid Aadhaar.");
    }
}
