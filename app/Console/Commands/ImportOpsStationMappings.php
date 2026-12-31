<?php

namespace App\Console\Commands;

use App\Services\OpsStationMappingService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;

#[Signature('sso:stations-import {file? : Reviewed mapping CSV; defaults to database/data/ops-station-mappings.csv} {--dry-run : Validate and report without saving}')]
#[Description('Import local mappings for the full station names in unchanged OPS SSO tokens')]
class ImportOpsStationMappings extends Command
{
    public function handle(OpsStationMappingService $service): int
    {
        try {
            $result = $service->import($this->argument('file') ?? database_path('data/ops-station-mappings.csv'), $this->option('dry-run'));
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $review = count($result['review']);
        $prefix = $this->option('dry-run') ? 'Dry run' : 'OPS station mappings imported';
        $this->info("{$prefix}: {$result['mapped']} mapped, {$result['choose_line']} with line selection, {$review} require review; {$result['changed']} changed, {$result['unchanged']} unchanged.");
        if ($review > 0) {
            $this->warn('These full OPS names are blocked from SSO until their local targets are reviewed:');
            $this->table(['OPS ID', 'Full token station name', 'OPS line', 'Review reason', 'Candidates (suggestions only)'], $result['review']);
        }

        return self::SUCCESS;
    }
}
