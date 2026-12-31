<?php

namespace Database\Seeders;

use App\Services\HistoricalSdmSeedService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class HistoricalEmployeeDataSeeder extends Seeder
{
    public function run(HistoricalSdmSeedService $history): void
    {
        $disk = Storage::disk('local');
        $path = 'seed-data/historical-employee-data.json';
        if (! $disk->exists($path)) {
            throw new RuntimeException("Upload the historical employee manifest to storage/app/private/{$path} and its XLSX workbooks to the same directory.");
        }

        $manifest = json_decode($disk->get($path), true, flags: JSON_THROW_ON_ERROR);
        $result = $history->seed($manifest, deduplicate: true);

        $this->command?->info("Historical employee SDMs: {$result['created']} created; {$result['skipped']} rows skipped.");
        foreach ($result['issues'] as $issue => $count) {
            $this->command?->warn("{$issue}: {$count} rows.");
        }
    }
}
