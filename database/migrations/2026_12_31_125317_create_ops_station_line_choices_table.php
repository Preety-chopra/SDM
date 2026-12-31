<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('ops_station_line_choices', function (Blueprint $table) {
            $table->foreignId('mapping_id')->constrained('ops_station_mappings')->cascadeOnDelete();
            $table->foreignId('station_id')->constrained('stations')->restrictOnDelete();
            $table->string('line_code', 20);
            $table->primary(['mapping_id', 'line_code']);
            $table->unique(['mapping_id', 'station_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ops_station_line_choices');
    }
};
