<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('service_deficiency_memos', function (Blueprint $table): void {
            $table->boolean('created_by_station_controller')->nullable();
            $table->text('sm_remarks')->nullable();
        });

        $stationControllers = DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.model_type', 'App\\Models\\User')
            ->where('roles.guard_name', 'web')
            ->whereIn('roles.name', ['station', 'station_controller'])
            ->select('model_has_roles.model_id');

        DB::table('service_deficiency_memos')->whereIn('created_by', $stationControllers)
            ->update(['created_by_station_controller' => true]);
        DB::table('service_deficiency_memos')->whereNull('created_by_station_controller')
            ->update(['created_by_station_controller' => false]);

        DB::table('service_deficiency_memos')
            ->where('created_by_station_controller', true)
            ->whereNotNull('station_record_brief_remarks')
            ->select(['id', 'station_record_brief_remarks'])
            ->chunkById(200, function (Collection $memos): void {
                $editsByMemo = DB::table('audit_logs')
                    ->where('event', 'memo.station_manager.edited')
                    ->where('auditable_type', 'App\\Models\\ServiceDeficiencyMemo')
                    ->whereIn('auditable_id', $memos->pluck('id'))
                    ->latest('id')
                    ->get(['auditable_id', 'before_values', 'after_values'])
                    ->groupBy('auditable_id');

                foreach ($memos as $memo) {
                    $original = $memo->station_record_brief_remarks;
                    $changedBySm = false;

                    // Walk back through audited SM edits that match the stored remarks.
                    foreach ($editsByMemo->get($memo->id, []) as $edit) {
                        $before = json_decode($edit->before_values ?? '{}', true);
                        $after = json_decode($edit->after_values ?? '{}', true);
                        if (! array_key_exists('station_record_brief_remarks', $after ?? [])
                            || ! array_key_exists('station_record_brief_remarks', $before ?? [])) {
                            continue;
                        }
                        if ($after['station_record_brief_remarks'] !== $original) {
                            break;
                        }

                        $changedBySm = $changedBySm || $before['station_record_brief_remarks'] !== $original;
                        $original = $before['station_record_brief_remarks'];
                    }

                    if ($changedBySm) {
                        DB::table('service_deficiency_memos')->where('id', $memo->id)->update([
                            'station_record_brief_remarks' => $original,
                            'sm_remarks' => $memo->station_record_brief_remarks,
                        ]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('service_deficiency_memos', function (Blueprint $table): void {
            $table->dropColumn(['created_by_station_controller', 'sm_remarks']);
        });
    }
};
