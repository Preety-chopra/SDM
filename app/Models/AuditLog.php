<?php

namespace App\Models;

use App\Support\WholeRupees;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

#[Fillable(['actor_id', 'event', 'auditable_type', 'auditable_id', 'before_values', 'after_values', 'ip_address', 'location', 'user_agent', 'request_id'])]
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }

    public function valuesForDisplay(array $values): array
    {
        $penaltyField = match ($this->event) {
            'memo.assessment.created' => 'proposed_total',
            'memo.deduction.recorded' => 'amount',
            'aft_cash_check.entry.reviewed' => 'penalty_amount',
            default => null,
        };

        if ($penaltyField !== null && is_numeric($values[$penaltyField] ?? null)) {
            $values[$penaltyField] = (int) WholeRupees::format($values[$penaltyField], grouped: false);
        }

        return $values;
    }

    protected function casts(): array
    {
        return ['before_values' => 'array', 'after_values' => 'array'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Audit logs are append-only.'));
        static::deleting(fn () => throw new \LogicException('Audit logs are append-only.'));
    }
}
