<?php

use App\Models\Contractor;
use App\Services\AuditService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $agency = Contractor::query()->whereIn('name', ['NCES (Nuvision Commercial & Escort Services)', 'Nuvision Commercial & Escort Services'])
                ->lockForUpdate()->first();
            if (! $agency) {
                return;
            }
            $before = $agency->only('code', 'address');
            if (blank($agency->code) && ! Contractor::query()->where('code', 'NCES')->exists()) {
                $agency->code = 'NCES';
            }
            if (blank($agency->address)) {
                $agency->address = "Ashirwad Sadan,Mehli\nShimla, HP";
            }
            if ($agency->isDirty()) {
                $agency->save();
                app(AuditService::class)->record($agency, null, 'contractor.updated', $before, $agency->only('code', 'address'));
            }
        });
    }

    public function down(): void
    {
        // Keep contractor contact details, which administrators may subsequently have edited.
    }
};
