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
        Schema::table('aft_cash_check_entries', function (Blueprint $table) {
            $table->unsignedBigInteger('overcharge_amount')->nullable();
            $table->text('aft_remarks')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('aft_cash_check_entries', function (Blueprint $table) {
            $table->dropColumn(['overcharge_amount', 'aft_remarks']);
        });
    }
};
