<?php

namespace Tests\Feature;

use App\Exceptions\SsoAuthenticationException;
use App\Models\AuditLog;
use App\Models\Line;
use App\Models\OpsStationMapping;
use App\Models\Station;
use App\Services\OpsStationMappingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class OpsStationMappingTest extends TestCase
{
    use RefreshDatabase;

    public function test_import_maps_full_ops_names_to_local_ids_and_audits_changes_idempotently(): void
    {
        $station = Station::factory()->create(['code' => 'NBAA', 'name' => 'SHAHEED STHAL NEW BUS ADDA', 'line_code' => '1']);
        $file = $this->mappingFile([$this->row()]);

        $this->artisan('sso:stations-import', ['file' => $file])->assertSuccessful();
        $this->artisan('sso:stations-import', ['file' => $file])->assertSuccessful();

        $this->assertDatabaseHas('ops_station_mappings', [
            'ops_id' => 248, 'ops_name' => 'SHAHEED STHAL (NEW BUS ADDA)',
            'normalized_name' => 'SHAHEED STHAL (NEW BUS ADDA)', 'station_id' => $station->id, 'status' => 'mapped',
        ]);
        $this->assertDatabaseCount('ops_station_mappings', 1);
        $audit = AuditLog::query()->sole();
        $this->assertSame('sso.station_mapping_imported', $audit->event);
        $this->assertSame($station->id, $audit->after_values['station_id']);
    }

    public function test_full_names_resolve_with_case_and_spacing_variations_without_changing_local_names(): void
    {
        $station = Station::factory()->create(['code' => 'NBAA', 'name' => 'SHAHEED STHAL NEW BUS ADDA', 'line_code' => '1']);
        $this->artisan('sso:stations-import', ['file' => $this->mappingFile([$this->row()])])->assertSuccessful();

        $resolved = app(OpsStationMappingService::class)->resolve("  shaheed  sthal (new bus adda) \t");

        $this->assertSame($station->id, $resolved->id);
        $this->assertSame('SHAHEED STHAL NEW BUS ADDA', $station->refresh()->name);
    }

    public function test_line_suffixes_select_distinct_station_records_with_the_same_local_name(): void
    {
        $red = Station::factory()->create(['code' => 'WC', 'name' => 'WELCOME', 'line_code' => '1']);
        $pink = Station::factory()->create(['code' => 'WC-7', 'name' => 'WELCOME', 'line_code' => '7']);
        $file = $this->mappingFile([
            $this->row(['ops_id' => '259', 'ops_name' => 'WELCOME-1', 'station_code' => 'WC']),
            $this->row(['ops_id' => '453', 'ops_name' => 'WELCOME-7', 'ops_line' => 'L-7', 'station_code' => 'WC-7', 'station_line' => '7']),
        ]);
        $this->artisan('sso:stations-import', ['file' => $file])->assertSuccessful();

        $this->assertSame($red->id, app(OpsStationMappingService::class)->resolve('WELCOME-1')->id);
        $this->assertSame($pink->id, app(OpsStationMappingService::class)->resolve('WELCOME-7')->id);
    }

    #[TestWith(['review', true, 'station_mapping_review_required'])]
    #[TestWith(['mapped', false, 'station_unavailable'])]
    public function test_pending_or_inactive_mappings_cannot_resolve(string $status, bool $active, string $reason): void
    {
        $station = Station::factory()->create(['is_active' => $active]);
        OpsStationMapping::query()->create([
            'ops_id' => 262, 'ops_name' => 'KASHMERE GATE', 'normalized_name' => 'KASHMERE GATE',
            'ops_line' => 'L-1/2', 'status' => $status, 'station_id' => $station->id, 'reason' => 'Choose the operational line.',
        ]);

        $this->expectException(SsoAuthenticationException::class);
        $this->expectExceptionMessage($reason);

        app(OpsStationMappingService::class)->resolve('KASHMERE GATE');
    }

    public function test_unknown_full_names_do_not_fall_back_to_matching_local_names_or_codes(): void
    {
        Station::factory()->create(['code' => 'WELCOME', 'name' => 'WELCOME']);

        $this->expectException(SsoAuthenticationException::class);
        $this->expectExceptionMessage('station_mapping_required');

        app(OpsStationMappingService::class)->resolve('WELCOME');
    }

    public function test_review_rows_are_reported_and_can_be_resolved_by_reimporting_a_reviewed_file(): void
    {
        $station = Station::factory()->create(['code' => 'KGM', 'name' => 'KASHMERE GATE', 'line_code' => '2']);
        $row = $this->row([
            'ops_id' => '262', 'ops_name' => 'KASHMERE GATE', 'ops_line' => 'L-1/2',
            'status' => 'review', 'station_code' => '', 'station_line' => '',
            'reason' => 'Multiple local lines: choose explicitly.', 'candidates' => 'KGR (1); KGM (2)',
        ]);
        $this->artisan('sso:stations-import', ['file' => $this->mappingFile([$row])])
            ->expectsOutputToContain('KASHMERE GATE')->assertSuccessful();
        $this->assertDatabaseHas('ops_station_mappings', ['ops_id' => 262, 'status' => 'review', 'station_id' => null]);

        $this->artisan('sso:stations-import', ['file' => $this->mappingFile([
            array_replace($row, ['status' => 'mapped', 'station_code' => 'KGM', 'station_line' => '2', 'reason' => 'Reviewed: use Line 2.']),
        ])])->assertSuccessful();

        $this->assertSame($station->id, app(OpsStationMappingService::class)->resolve('KASHMERE GATE')->id);
        $audit = AuditLog::query()->latest('id')->first();
        $this->assertSame('review', $audit->before_values['status']);
        $this->assertSame('mapped', $audit->after_values['status']);
    }

    #[TestWith(['station_code', ''])]
    #[TestWith(['station_line', ''])]
    #[TestWith(['status', 'approve'])]
    public function test_invalid_import_rolls_back_all_mapping_changes_and_audits(string $field, string $value): void
    {
        Station::factory()->create(['code' => 'NBAA', 'line_code' => '1']);
        $file = $this->mappingFile([
            $this->row(),
            $this->row(['ops_id' => '249', 'ops_name' => 'HINDON RIVER', $field => $value]),
        ]);

        $this->artisan('sso:stations-import', ['file' => $file])->assertFailed();

        $this->assertDatabaseCount('ops_station_mappings', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_duplicate_normalized_token_names_are_rejected_atomically(): void
    {
        Station::factory()->create(['code' => 'NBAA', 'line_code' => '1']);
        $file = $this->mappingFile([$this->row(), $this->row(['ops_id' => '249', 'ops_name' => ' shaheed  sthal (new bus adda) '])]);

        $this->artisan('sso:stations-import', ['file' => $file])->assertFailed();

        $this->assertDatabaseCount('ops_station_mappings', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    #[TestWith(['MISSING', '1', '1'])]
    #[TestWith(['NBAA', '7', '1'])]
    public function test_targets_that_differ_in_the_live_database_are_flagged_for_review(string $code, string $expectedLine, string $actualLine): void
    {
        Station::factory()->create(['code' => 'NBAA', 'line_code' => $actualLine]);

        $this->artisan('sso:stations-import', ['file' => $this->mappingFile([
            $this->row(['station_code' => $code, 'station_line' => $expectedLine]),
        ])])->expectsOutputToContain('Local database mismatch')->assertSuccessful();

        $this->assertDatabaseHas('ops_station_mappings', ['ops_id' => 248, 'status' => 'review', 'station_id' => null]);
        $this->assertSame('review', AuditLog::query()->sole()->after_values['status']);
    }

    #[TestWith(['WELCOME'])]
    #[TestWith(['WELCOME-2'])]
    #[TestWith(['WEL-COME-1'])]
    #[TestWith(['WÉLCOME-1'])]
    public function test_unlisted_variations_of_a_known_full_name_are_rejected(string $name): void
    {
        $station = Station::factory()->create();
        OpsStationMapping::query()->create([
            'ops_id' => 259, 'ops_name' => 'WELCOME-1', 'normalized_name' => 'WELCOME-1',
            'ops_line' => 'L-1', 'station_id' => $station->id, 'status' => 'mapped', 'reason' => 'Explicit line 1 mapping.',
        ]);

        $this->expectException(SsoAuthenticationException::class);
        $this->expectExceptionMessage('station_mapping_required');

        app(OpsStationMappingService::class)->resolve($name);
    }

    public function test_dry_run_validates_targets_without_writing_mappings_or_audits(): void
    {
        Station::factory()->create(['code' => 'NBAA', 'line_code' => '1']);

        $this->artisan('sso:stations-import', ['file' => $this->mappingFile([$this->row()]), '--dry-run' => true])->assertSuccessful();

        $this->assertDatabaseCount('ops_station_mappings', 0);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_audit_failure_rolls_back_the_mapping_import(): void
    {
        Station::factory()->create(['code' => 'NBAA', 'line_code' => '1']);
        AuditLog::creating(function (AuditLog $audit): void {
            if ($audit->event === 'sso.station_mapping_imported') {
                throw new RuntimeException('Audit storage is unavailable.');
            }
        });

        $this->artisan('sso:stations-import', ['file' => $this->mappingFile([$this->row()])])->assertFailed();

        $this->assertDatabaseCount('ops_station_mappings', 0);
    }

    public function test_mapping_schema_can_be_rolled_back_without_removing_local_stations(): void
    {
        $station = Station::factory()->create();
        $choices = require database_path('migrations/2026_12_31_125317_create_ops_station_line_choices_table.php');
        $migration = require database_path('migrations/2026_12_31_122354_create_ops_station_mappings_table.php');

        $choices->down();
        $migration->down();

        $this->assertFalse(Schema::hasTable('ops_station_line_choices'));
        $this->assertFalse(Schema::hasTable('ops_station_mappings'));
        $this->assertModelExists($station);
    }

    public function test_approved_interchange_import_requires_one_exact_active_station_per_line_and_audits_revocation(): void
    {
        $row = $this->row([
            'ops_id' => '262', 'ops_name' => 'KASHMERE GATE', 'ops_line' => 'L-1/2',
            'status' => 'choose_line', 'station_code' => '', 'station_line' => '1/2',
        ]);
        $file = $this->mappingFile([$row]);
        $red = Line::query()->create(['code' => '1', 'name' => 'Red Line', 'is_active' => true]);
        $yellow = Line::query()->create(['code' => '2', 'name' => 'Yellow Line', 'is_active' => true]);
        Station::factory()->create(['name' => 'Kashmere Gate', 'line_id' => $red->id, 'code' => 'KGR']);
        $second = Station::factory()->create(['name' => 'Kashmere Gate-6', 'line_id' => $yellow->id, 'code' => 'KGM']);
        $this->artisan('sso:stations-import', ['file' => $file])->assertSuccessful();
        $this->assertDatabaseHas('ops_station_mappings', ['ops_id' => 262, 'status' => 'review']);
        $this->assertDatabaseCount('ops_station_line_choices', 0);

        $second->update(['name' => 'Kashmere Gate']);
        $this->artisan('sso:stations-import', ['file' => $file])->assertSuccessful();
        $this->artisan('sso:stations-import', ['file' => $file])->assertSuccessful();
        $this->assertDatabaseCount('ops_station_line_choices', 2);
        $this->assertDatabaseCount('audit_logs', 2);
        $this->assertSame('2', AuditLog::latest('id')->first()->after_values['line_choices'][$second->id]['line_code']);

        Station::factory()->create(['name' => 'KASHMERE GATE', 'line_id' => $red->id]);
        $this->artisan('sso:stations-import', ['file' => $file])->assertSuccessful();
        $this->assertDatabaseHas('ops_station_mappings', ['ops_id' => 262, 'status' => 'review']);
        $this->assertDatabaseCount('ops_station_line_choices', 0);
        $this->assertSame('2', AuditLog::latest('id')->first()->before_values['line_choices'][$second->id]['line_code']);
    }

    #[TestWith(['267', 'INDERLOK', '1/5', 'Inderlok', 'Inderlok'])]
    #[TestWith(['290', 'RAJIV CHOWK', '2/3', 'Rajiv Chowk', 'Rajiv Chowk'])]
    #[TestWith(['332', 'KIRTI NAGAR', '3/5', 'Kirtinagar', 'Kirti Nagar'])]
    #[TestWith(['340', 'MANDI HOUSE', '3/6', 'Mandi House', 'Mandi House'])]
    #[TestWith(['492', 'DWARKA SECTOR 21', '3/AEL', 'DWARKA 21', 'DWARKA 21'])]
    public function test_reviewed_interchanges_keep_both_explicit_targets(string $id, string $name, string $lines, string $firstName, string $secondName): void
    {
        $targets = [];
        foreach (explode('/', $lines) as $index => $code) {
            $line = Line::query()->create(['code' => $code, 'name' => 'Metro '.$code, 'is_active' => true]);
            $targets[] = Station::factory()->create([
                'code' => 'CHOICE-'.$index, 'name' => $index === 0 ? $firstName : $secondName,
                'line_id' => $line->id, 'line_code' => $code,
            ]);
        }
        $file = $this->mappingFile([$this->row([
            'ops_id' => $id, 'ops_name' => $name, 'ops_line' => 'L-'.$lines, 'status' => 'choose_line',
            'station_code' => 'CHOICE-0;CHOICE-1', 'station_line' => $lines, 'reason' => 'Both candidates approved by owner.',
        ])]);

        $this->artisan('sso:stations-import', ['file' => $file])->assertSuccessful();
        $this->artisan('sso:stations-import', ['file' => $file])->assertSuccessful();

        $this->assertSame(array_map(fn ($station) => $station->id, $targets),
            app(OpsStationMappingService::class)->memoChoices($name)->modelKeys());
        $this->assertDatabaseCount('audit_logs', 1);
        $targets[1]->update(['is_active' => false]);
        $this->expectException(SsoAuthenticationException::class);
        app(OpsStationMappingService::class)->forLogin($name);
    }

    public function test_duplicate_full_names_do_not_silently_select_one_mapping(): void
    {
        $station = Station::factory()->create();
        foreach ([262, 600] as $id) {
            OpsStationMapping::query()->create([
                'ops_id' => $id, 'ops_name' => 'KASHMERE GATE', 'normalized_name' => 'KASHMERE GATE',
                'ops_line' => 'L-1', 'station_id' => $station->id, 'status' => 'mapped', 'reason' => 'Test duplicate.',
            ]);
        }

        $this->expectException(SsoAuthenticationException::class);
        $this->expectExceptionMessage('station_mapping_required');
        app(OpsStationMappingService::class)->forLogin('KASHMERE GATE');
    }

    public function test_north_pitampura_keeps_both_approved_stations_on_line_eight(): void
    {
        $line = Line::query()->create(['code' => '8', 'name' => 'Magenta Line', 'is_active' => true]);
        foreach (['NPPR' => 'Haiderpur Village', 'PHVR' => 'Uttari Pitampura-Prashant Vihar'] as $code => $name) {
            Station::factory()->create(['code' => $code, 'name' => $name, 'line_id' => $line->id, 'line_code' => '8']);
        }
        $row = $this->row([
            'ops_id' => '507', 'ops_name' => 'North Pitampura', 'ops_line' => 'L-8',
            'status' => 'choose_line', 'station_code' => 'NPPR;PHVR', 'station_line' => '8/8',
        ]);

        $this->artisan('sso:stations-import', ['file' => $this->mappingFile([$row])])->assertSuccessful();

        $this->assertSame(['NPPR', 'PHVR'], app(OpsStationMappingService::class)->memoChoices('NORTH PITAMPURA')->pluck('code')->all());
        $migration = require database_path('migrations/2026_12_31_144410_add_approved_names_to_ops_station_line_choices.php');
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Cannot roll back while a mapping has multiple approved stations on the same line.');
        $migration->down();
    }

    private function row(array $overrides = []): array
    {
        return array_replace([
            'ops_id' => '248', 'ops_name' => 'SHAHEED STHAL (NEW BUS ADDA)', 'ops_line' => 'L-1',
            'status' => 'mapped', 'station_code' => 'NBAA', 'station_line' => '1',
            'reason' => 'Unique station on the same line after punctuation normalization.', 'candidates' => '',
        ], $overrides);
    }

    private function mappingFile(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ops-stations-');
        $file = fopen($path, 'w');
        fputcsv($file, array_keys($this->row()), escape: '');
        foreach ($rows as $row) {
            fputcsv($file, $row, escape: '');
        }
        fclose($file);
        $this->beforeApplicationDestroyed(fn () => unlink($path));

        return $path;
    }
}
