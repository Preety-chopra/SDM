<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['contractor_id', 'contract_group', 'sequence', 'letter_number', 'letter_date', 'agency_name', 'agency_address', 'contract_number', 'employees', 'copy_to'])]
class RecallLetter extends Model
{
    protected $hidden = ['employees'];

    protected function casts(): array
    {
        return ['letter_date' => 'date', 'employees' => 'encrypted:array', 'sequence' => 'integer'];
    }

    public function memos(): BelongsToMany
    {
        return $this->belongsToMany(ServiceDeficiencyMemo::class, 'recall_letter_memos', 'recall_letter_id', 'memo_id');
    }
}
