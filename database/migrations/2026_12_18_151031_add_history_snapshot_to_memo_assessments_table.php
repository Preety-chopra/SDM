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
        Schema::table('memo_assessments', function (Blueprint $table): void {
            $table->decimal('cumulative_negative_points', 14, 2)->nullable()->after('negative_points');
            $table->unsignedInteger('previous_final_warning_count')->nullable()->after('cumulative_negative_points');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('memo_assessments', function (Blueprint $table): void {
            $table->dropColumn(['cumulative_negative_points', 'previous_final_warning_count']);
        });
    }
};
