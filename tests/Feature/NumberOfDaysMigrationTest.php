<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class NumberOfDaysMigrationTest extends TestCase
{
    public function test_upgrade_and_rollback_preserve_existing_short_deployment_details(): void
    {
        Schema::create('memo_deficiencies', function (Blueprint $table): void {
            $table->id();
            $table->string('type');
            $table->unsignedInteger('shortfall_count')->nullable();
            $table->text('remarks')->nullable();
        });
        $deficiency = ['type' => 'short_deployment', 'shortfall_count' => 3, 'remarks' => 'Existing incident'];
        DB::table('memo_deficiencies')->insert($deficiency);
        $migration = require database_path('migrations/2026_12_21_113122_add_number_of_days_to_memo_deficiencies_table.php');

        $migration->up();

        $this->assertDatabaseHas('memo_deficiencies', [...$deficiency, 'number_of_days' => null]);
        DB::table('memo_deficiencies')->update(['number_of_days' => 2]);

        $migration->down();

        $this->assertFalse(Schema::hasColumn('memo_deficiencies', 'number_of_days'));
        $this->assertDatabaseHas('memo_deficiencies', $deficiency);
    }
}
