<?php

namespace App\Http\Requests;

class SaveRecallLetterRequest extends RecallLetterFilterRequest
{
    public function rules(): array
    {
        $required = $this->isMethod('patch') ? 'required' : 'nullable';

        $rules = [
            'letter_number' => [$required, 'string', 'max:255'],
            'letter_date' => [$required, 'date_format:Y-m-d'],
            'copy_to' => ['nullable', 'string', 'max:5000'],
        ];

        if ($this->isMethod('post')) {
            $rules += $this->dateRules();
            $rules['agency_code'] = ['nullable', 'string', 'max:50'];
            $rules['agency_address'] = ['nullable', 'string', 'max:2000'];
            $rules['suggested_number'] = ['nullable', 'string', 'max:255'];
            $rules['employee_details'] = ['sometimes', 'array'];
            $rules['employee_details.*'] = ['array:staff_id,name,father_name,designation,employee_number,birth_date'];
            $rules['employee_details.*.staff_id'] = ['nullable', 'integer', 'min:1'];
            foreach (['name', 'father_name', 'designation', 'employee_number', 'birth_date'] as $field) {
                $rules['employee_details.*.'.$field] = ['nullable', 'string', 'max:255'];
            }
            $rules['employee_aadhaar'] = ['sometimes', 'array'];
            $rules['employee_aadhaar.*'] = ['nullable', 'string', 'max:30'];
        }

        return $rules;
    }
}
