<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\SdmGoLiveCleanupService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('sdm:purge-test-data {--actor= : Enabled administrator user ID for the audit log} {--dry-run : Preview without making changes} {--force : Skip interactive confirmation}')]
#[Description('Permanently remove application-created SDMs and reset serial sequences before go-live')]
class PurgeTestSdms extends Command
{
    public function handle(SdmGoLiveCleanupService $cleanup): int
    {
        $counts = $cleanup->counts();
        $this->table(['Records', 'Count'], [
            ['Application-created SDMs (all statuses, including soft-deleted)', $counts['sdms']],
            ['Of which soft-deleted', $counts['soft_deleted_sdms']],
            ['Recall letters', $counts['recall_letters']],
            ['Serial sequence periods', $counts['serial_sequences']],
            ['Stored SDM files', $counts['stored_files']],
        ]);

        $this->info('Historical SDMs, master data and existing audit logs are preserved.');

        if ($this->option('dry-run')) {
            $this->info('Dry run complete. No changes made.');

            return self::SUCCESS;
        }

        if (! $this->laravel->isDownForMaintenance()) {
            $this->error('Enable maintenance mode with php artisan down before purging test SDMs.');

            return self::FAILURE;
        }

        $actorId = (string) $this->option('actor');
        $actor = ctype_digit($actorId) ? User::query()->find($actorId) : null;
        if (! $actor || ! $actor->is_enabled || ! $actor->hasRole(UserRole::Administrator)) {
            $this->error('Specify an enabled administrator user ID with --actor.');

            return self::FAILURE;
        }

        if (! $this->option('force') && ! $this->confirm('Permanently delete all application-created SDMs and reset their serial sequences?')) {
            $this->warn('Cleanup cancelled.');

            return self::FAILURE;
        }

        if (! $cleanup->purge($actor)) {
            $this->error('Database cleanup committed, but SDM file cleanup failed. Keep maintenance mode enabled and retry the command.');

            return self::FAILURE;
        }

        $this->info('Test SDM cleanup complete. Serial numbering will restart at 01 for each period.');

        return self::SUCCESS;
    }
}
