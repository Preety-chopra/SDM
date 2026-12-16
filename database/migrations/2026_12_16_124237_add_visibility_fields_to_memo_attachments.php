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
        Schema::table('memo_attachments', function (Blueprint $table) {
            $table->string('origin_role')->nullable();
            $table->timestamp('shared_with_line_at')->nullable();
        });
        Schema::table('memo_approval_attachments', function (Blueprint $table) {
            $table->timestamp('shared_with_line_at')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('memo_approval_attachments', function (Blueprint $table) {
            $table->dropColumn('shared_with_line_at');
        });
        Schema::table('memo_attachments', function (Blueprint $table) {
            $table->dropColumn(['origin_role', 'shared_with_line_at']);
        });
    }
};
