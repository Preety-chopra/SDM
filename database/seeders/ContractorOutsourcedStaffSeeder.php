<?php

namespace Database\Seeders;

use App\Services\ContractorOutsourcedStaffSeedService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class ContractorOutsourcedStaffSeeder extends Seeder
{
    public function run(ContractorOutsourcedStaffSeedService $staff): void
    {
        $disk = Storage::disk('local');
        $paths = [];
        foreach (array_keys(ContractorOutsourcedStaffSeedService::WORKBOOKS) as $filename) {
            $path = 'seed-data/contractor-staff/'.$filename;
            if (! $disk->exists($path)) {
                throw new RuntimeException("Upload the private workbook to storage/app/private/{$path} before running ContractorOutsourcedStaffSeeder.");
            }
            $paths[] = $disk->path($path);
        }
        $result = $staff->seed($paths);

        foreach ($result['by_contractor'] as $name => $counts) {
            $this->command?->info("{$name}: {$counts['created']} created; {$counts['skipped']} skipped; {$counts['conflicts']} conflicting; {$counts['invalid_aadhaar']} invalid Aadhaar.");
        }
        foreach ($result['warnings'] as $warning) {
            $this->command?->warn($warning);
        }
        $this->command?->info("Contractor staff: {$result['created']} created; {$result['skipped']} skipped; {$result['conflicts']} conflicts; {$result['invalid_aadhaar']} invalid Aadhaar.");
    }
}
