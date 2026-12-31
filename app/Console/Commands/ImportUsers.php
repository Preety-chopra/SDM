<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\UserImportService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

#[Signature('users:import {file : Path to the source XLSX workbook} {--actor= : Enabled user ID with user creation and role management permissions} {--dry-run : Validate and report without writing}')]
#[Description('Import users, roles and designations without overwriting existing employee numbers')]
class ImportUsers extends Command
{
    public function handle(UserImportService $importer): int
    {
        $actor = User::query()->find($this->option('actor'));

        try {
            $result = $importer->import($this->argument('file'), $actor, (bool) $this->option('dry-run'));
        } catch (ValidationException $exception) {
            foreach ($exception->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->error($message);
                }
            }

            return self::FAILURE;
        }

        $prefix = $this->option('dry-run') ? 'Dry run' : 'Import complete';
        $this->info("{$prefix}: {$result['created']} new users; {$result['skipped']} existing employee numbers skipped; {$result['designations_created']} new designations.");

        return self::SUCCESS;
    }
}
