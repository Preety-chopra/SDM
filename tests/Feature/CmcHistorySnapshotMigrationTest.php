<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CmcHistorySnapshotMigrationTest extends TestCase
{
    public function test_upgrade_and_rollback_preserve_existing_reviews(): void
    {
        Schema::create('memo_assessments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('negative_points')->nullable();
            $table->string('staff_action')->nullable();
        });
        $review = ['id' => 1, 'negative_points' => 7, 'staff_action' => 'warning'];
        DB::table('memo_assessments')->insert($review);
        $migration = require database_path('migrations/2026_12_18_151031_add_history_snapshot_to_memo_assessments_table.php');

        $migration->up();

        $this->assertDatabaseHas('memo_assessments', [
            ...$review, 'cumulative_negative_points' => null, 'previous_final_warning_count' => null,
        ]);
        DB::table('memo_assessments')->where('id', 1)->update([
            'cumulative_negative_points' => '103.50', 'previous_final_warning_count' => 3,
        ]);

        $migration->down();

        $this->assertFalse(Schema::hasColumn('memo_assessments', 'cumulative_negative_points'));
        $this->assertFalse(Schema::hasColumn('memo_assessments', 'previous_final_warning_count'));
        $this->assertDatabaseHas('memo_assessments', $review);
    }
}
