
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ops_station_mappings', function (Blueprint $table) {

            // Remove unique constraint so normalized names can repeat.
            $table->dropUnique(
                'ops_station_mappings_normalized_name_unique'
            );

            // Allow longer station names.
            $table->string('ops_name', 100)->change();

            // Normalized names can now be duplicated.
            $table->string('normalized_name', 100)->change();

            // OPS line and reason can be empty.
            $table->string('ops_line', 20)->nullable()->change();

            $table->string('reason', 500)->nullable()->change();

            // Keep candidates as TEXT because existing data is plain text.
            $table->index('normalized_name');

            // Useful for filtering mapping records.
            $table->index(['status', 'station_id']);
        });
    }

    public function down(): void
    {
        Schema::table('ops_station_mappings', function (Blueprint $table) {

            $table->dropIndex(
                'ops_station_mappings_normalized_name_index'
            );

            $table->dropIndex(
                'ops_station_mappings_status_station_id_index'
            );

            $table->string('ops_name', 50)->change();

            $table->string('normalized_name', 50)->change();

            $table->string('ops_line', 20)->nullable(false)->change();

            $table->string('reason', 500)->nullable(false)->change();

            $table->unique('normalized_name');
        });
    }
};
