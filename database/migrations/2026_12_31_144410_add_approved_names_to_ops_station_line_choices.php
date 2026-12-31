<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $this->rebuild(true);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('ops_station_line_choices')->groupBy('mapping_id', 'line_code')->havingRaw('COUNT(*) > 1')->exists()) {
            throw new LogicException('Cannot roll back while a mapping has multiple approved stations on the same line.');
        }
        $this->rebuild(false);
    }

    private function rebuild(bool $multipleStations): void
    {
        Schema::create('ops_station_choices_next', function (Blueprint $table) use ($multipleStations): void {
            $version = $multipleStations ? 'v2' : 'v1';
            $table->foreignId('mapping_id')->constrained('ops_station_mappings', indexName: 'ops_choices_'.$version.'_mapping_fk')->cascadeOnDelete();
            $table->foreignId('station_id')->constrained('stations', indexName: 'ops_choices_'.$version.'_station_fk')->restrictOnDelete();
            $table->string('line_code', 20);
            if ($multipleStations) {
                $table->string('station_name', 255)->nullable();
                $table->primary(['mapping_id', 'station_id']);
                $table->index(['mapping_id', 'line_code']);
            } else {
                $table->primary(['mapping_id', 'line_code']);
                $table->unique(['mapping_id', 'station_id']);
            }
        });
        $rows = DB::table('ops_station_line_choices')->get()->map(function (object $row) use ($multipleStations): array {
            $values = ['mapping_id' => $row->mapping_id, 'station_id' => $row->station_id, 'line_code' => $row->line_code];

            return $multipleStations ? $values + ['station_name' => null] : $values;
        })->all();
        if ($rows !== []) {
            DB::table('ops_station_choices_next')->insert($rows);
        }
        Schema::drop('ops_station_line_choices');
        Schema::rename('ops_station_choices_next', 'ops_station_line_choices');
    }
};
