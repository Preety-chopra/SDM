<?php

namespace Database\Seeders;

use App\Services\SkmOutsourcedStaffSeedService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class SkmOutsourcedStaffSeeder extends Seeder
{
    public function run(SkmOutsourcedStaffSeedService $staff): void
    {
        $disk = Storage::disk('local');
        $path = 'seed-data/skm-outsourced-staff.xlsx';
        if (! $disk->exists($path)) {
            throw new RuntimeException("Upload the private SKM workbook to storage/app/private/{$path} before running SkmOutsourcedStaffSeeder.");
        }

        $result = $staff->seed($disk->path($path));

        $this->command?->info("SKM outsourced staff: {$result['created']} created; {$result['updated']} updated; {$result['unchanged']} unchanged.");
    }
}
