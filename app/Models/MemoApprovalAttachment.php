<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['memo_approval_id', 'original_name', 'storage_path', 'mime_type', 'size_bytes', 'uploaded_by', 'shared_with_line_at'])]
class MemoApprovalAttachment extends Model
{
    protected function casts(): array
    {
        return ['shared_with_line_at' => 'datetime'];
    }

    public function approval(): BelongsTo
    {
        return $this->belongsTo(MemoApproval::class, 'memo_approval_id');
    }
}
