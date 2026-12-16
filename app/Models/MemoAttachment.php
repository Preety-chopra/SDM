<?php

namespace App\Models;

use App\Enums\UserRole;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['memo_id', 'original_name', 'storage_path', 'mime_type', 'size_bytes', 'uploaded_by', 'origin_role', 'shared_with_line_at'])]
class MemoAttachment extends Model
{
    protected function casts(): array
    {
        return ['shared_with_line_at' => 'datetime'];
    }

    public function originRole(): ?string
    {
        if ($this->origin_role !== null) {
            return $this->origin_role;
        }

        // Older assessment files predate the recorded origin role.
        if (str_starts_with($this->storage_path, "sdm-memos/{$this->memo_id}/assessments/")) {
            return UserRole::CmcStaff->value;
        }

        return $this->uploader?->roles->first()?->name;
    }

    public function isFromCmc(): bool
    {
        return in_array($this->originRole(), array_map(fn (UserRole $role): string => $role->value, UserRole::cmcRoles()), true);
    }

    public function memo(): BelongsTo
    {
        return $this->belongsTo(ServiceDeficiencyMemo::class, 'memo_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
