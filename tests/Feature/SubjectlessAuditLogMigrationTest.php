<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class SubjectlessAuditLogMigrationTest extends TestCase
{
    public function test_upgrade_and_rollback_preserve_existing_subjects(): void
    {
        $this->createAuditTable();
        DB::table('audit_logs')->insert(['event' => 'auth.login', 'auditable_type' => 'App\\Models\\User', 'auditable_id' => 1]);
        $migration = require database_path('migrations/2026_12_12_180909_allow_subjectless_audit_logs.php');

        $migration->up();
        $migration->down();

        $this->assertDatabaseHas('audit_logs', ['event' => 'auth.login', 'auditable_type' => 'App\\Models\\User', 'auditable_id' => 1]);
    }

    public function test_rollback_refuses_to_discard_subjectless_security_events(): void
    {
        $this->createAuditTable();
        $migration = require database_path('migrations/2026_12_12_180909_allow_subjectless_audit_logs.php');
        $migration->up();
        DB::table('audit_logs')->insert(['event' => 'auth.captcha_failed']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot require audit subjects while subjectless security events exist.');

        try {
            $migration->down();
        } finally {
            $this->assertDatabaseHas('audit_logs', ['event' => 'auth.captcha_failed', 'auditable_type' => null, 'auditable_id' => null]);
        }
    }

    private function createAuditTable(): void
    {
        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('event');
            $table->string('auditable_type');
            $table->unsignedBigInteger('auditable_id');
        });
    }
}
