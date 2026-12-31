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
        Schema::create('ops_station_mappings', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('ops_id')->unique();
            $table->string('ops_name', 50);
            $table->string('normalized_name', 50)->unique();
            $table->string('ops_line', 20);
            $table->foreignId('station_id')->nullable()->constrained('stations')->restrictOnDelete();
            $table->string('status', 20)->default('review');
            $table->string('reason', 500);
            $table->text('candidates')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ops_station_mappings');
    }
};
