<?php

namespace App\Http\Requests;

use App\Enums\UserRole;
use App\Models\ServiceDeficiencyMemo;

class UpdateMemoRequest extends MemoRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $memo = $this->route('sdm_memo');
        if ($memo instanceof ServiceDeficiencyMemo
            && $this->user()->hasRole(UserRole::StationManager->value)
            && $memo->wasCreatedByStationController()) {
            $this->getInputSource()->remove('station_record_brief_remarks');
            if ($memo->station_record_brief_remarks !== null) {
                $this->merge(['station_record_brief_remarks' => $memo->station_record_brief_remarks]);
            }

            $remarks = $this->input('deficiency_remarks', []);
            if (is_array($remarks) || $remarks === null) {
                foreach ($memo->deficiencies->whereNotNull('remarks') as $deficiency) {
                    $remarks[$deficiency->type->value] = $deficiency->remarks;
                }
                $this->merge(['deficiency_remarks' => $remarks]);
            }

            $cashCheck = $this->input('cash_check');
            if (is_array($cashCheck)) {
                $cashCheck['remarks'] = $memo->cashCheck?->remarks;
                $this->merge(['cash_check' => $cashCheck]);
            }
        }
    }

    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('sdm_memo'));
    }

    public function rules(): array
    {
        return [
            ...parent::rules(),
            'sm_remarks' => $this->user()->can('updateRemarks', $this->route('sdm_memo'))
                ? ['sometimes', 'nullable', 'string', 'max:5000']
                : ['prohibited'],
        ];
    }

    public function attributes(): array
    {
        return [...parent::attributes(), 'sm_remarks' => 'SM remarks'];
    }

    protected function isSubmission(): bool
    {
        return false;
    }
}
