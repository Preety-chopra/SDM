<?php

namespace App\Services;

use App\Contracts\Repositories\ServiceDeficiencyMemoRepositoryInterface;
use App\Enums\DeficiencyType;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use App\Support\DeficiencyCatalog;
use Illuminate\Validation\ValidationException;

final class MemoDeficiencyService
{
    public function __construct(private ServiceDeficiencyMemoRepositoryInterface $memos, private AuditService $audit) {}

    public function addFromAssessment(ServiceDeficiencyMemo $memo, User $actor, array $data, array &$storedPaths): void
    {
        $additions = $data['additional_deficiencies'] ?? [];
        if ($additions === []) {
            return;
        }
        abort_unless($actor->id !== $memo->created_by && $actor->can('act', $memo), 403);
        $before = $memo->deficiencies->map(fn ($deficiency): array => ['type' => $deficiency->type->value])->all();
        $selected = array_column($data['items'], 'contract_penalty_clause_id');
        foreach ($additions as $details) {
            $type = DeficiencyType::from($details['type']);
            if ($memo->deficiencies->contains('type', $type)) {
                throw ValidationException::withMessages(['additional_deficiencies' => 'This deficiency is already recorded on the SDM.']);
            }
            $serial = DeficiencyCatalog::serialNumberFor($memo->service_type, $type);
            $clause = $memo->serviceContract->penaltyClauses->firstWhere('serial_number', $serial);
            if ($serial !== null && ($clause === null || ! in_array($clause->id, $selected))) {
                throw ValidationException::withMessages(['items' => 'Assess the contractual clause for each added deficiency.']);
            }
            $this->memos->appendDeficiency($memo, $details);
        }
        foreach ($data['deficiency_attachments'] ?? [] as $file) {
            $path = $file->store("sdm-memos/{$memo->id}/deficiencies", 'local');
            $storedPaths[] = $path;
            $this->memos->attachDeficiencyEvidence($memo, [
                'original_name' => $file->getClientOriginalName(), 'storage_path' => $path,
                'mime_type' => $file->getMimeType(), 'size_bytes' => $file->getSize(), 'uploaded_by' => $actor->id,
                'origin_role' => $memo->currentWorkflowStep?->role ?? $actor->roles->first()?->name,
            ]);
        }
        $memo->load(['deficiencies.lateReporting', 'cashCheck', 'publicComplaint']);
        $this->memos->update($memo, ['updated_by' => $actor->id]);
        $this->audit->record($memo, $actor, 'memo.deficiencies.added', ['deficiencies' => $before], [
            'deficiencies' => $memo->deficiencies->map(fn ($deficiency): array => ['type' => $deficiency->type->value])->all(),
            'added' => array_values($additions),
        ]);
    }
}
