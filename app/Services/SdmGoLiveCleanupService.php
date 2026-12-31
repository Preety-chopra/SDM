<?php

namespace App\Services;

use App\Contracts\Repositories\ServiceDeficiencyMemoRepositoryInterface;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

final class SdmGoLiveCleanupService
{
    public function __construct(
        private ServiceDeficiencyMemoRepositoryInterface $memos,
        private AuditService $audit,
    ) {}

    /** @return array<string, int> */
    public function counts(): array
    {
        return $this->memos->goLiveCleanupCounts() + [
            'stored_files' => count(Storage::disk('local')->allFiles('sdm-memos')),
        ];
    }

    public function purge(User $actor): bool
    {
        DB::transaction(function () use ($actor): void {
            $before = $this->memos->goLiveCleanupCounts();
            $this->memos->purgeForGoLive();

            $this->audit->record(null, $actor, 'sdm.test_data.purged', $before, $this->memos->goLiveCleanupCounts());
        });

        // After the commit, a retry can remove any remaining files, including orphaned uploads.
        return Storage::disk('local')->deleteDirectory('sdm-memos');
    }
}
