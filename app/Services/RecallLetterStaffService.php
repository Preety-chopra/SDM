<?php

namespace App\Services;

use App\Contracts\Repositories\OutsourcedStaffRepositoryInterface;
use App\Models\OutsourcedStaff;
use App\Models\ServiceDeficiencyMemo;
use App\Support\OutsourcedStaffIdentifier;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class RecallLetterStaffService
{
    private const FIELDS = ['name', 'father_name', 'designation', 'employee_number', 'birth_date'];

    public function __construct(private OutsourcedStaffRepositoryInterface $staff) {}

    public function preview(int $contractorId, Collection $memos, array $entered): Collection
    {
        return $this->rows($contractorId, $memos, $entered)->map(function (array $row): array {
            $details = $row['details'];
            $details['aadhaar'] = filled($details['aadhaar']) ? OutsourcedStaffIdentifier::mask($details['aadhaar']) : '';

            return ['staff_id' => $row['staff_id'], 'details' => $details, 'locked' => $row['locked']];
        });
    }

    public function lookup(int $contractorId, string $identifier): array
    {
        $hash = OutsourcedStaffIdentifier::hash(OutsourcedStaffIdentifier::aadhaar($identifier));
        $matches = $this->staff->matchingRecallStaff($contractorId, [$identifier], $hash === null ? [] : [$hash]);
        if ($matches->count() !== 1) {
            return ['staff_id' => null, 'message' => $matches->isEmpty()
                ? 'No employee matches this number for the contractor. Enter the employee details below.'
                : 'More than one employee matches. Search by employee number or enter the employee details below.'];
        }

        $person = $matches->first();
        $details = $this->profile($person);
        $details['aadhaar'] = $details['aadhaar'] === null ? null : OutsourcedStaffIdentifier::mask($details['aadhaar']);

        return ['staff_id' => $person->id, ...$details];
    }

    public function complete(int $contractorId, Collection $memos, array $entered, array $aadhaar): array
    {
        $details = [];
        $numbers = [];
        $errors = [];
        foreach ($this->rows($contractorId, $memos, $entered) as $memoId => $row) {
            if ($row['invalid_staff']) {
                $errors["employee_details.$memoId.staff_id"] = 'Look up an employee from this contractor or enter the details manually.';
            }
            $details[$memoId] = Arr::only($row['details'], self::FIELDS);
            $numbers[$memoId] = $row['details']['aadhaar'] ?? OutsourcedStaffIdentifier::aadhaar($aadhaar[$memoId] ?? '');
        }

        $validator = Validator::make(['employee_details' => $details, 'employee_aadhaar' => $numbers], [
            'employee_details.*.name' => ['required', 'string', 'max:255'],
            'employee_details.*.father_name' => ['required', 'string', 'max:255'],
            'employee_details.*.designation' => ['required', 'string', 'max:255'],
            'employee_details.*.employee_number' => ['required', 'string', 'max:100'],
            'employee_details.*.birth_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'employee_aadhaar.*' => ['required', 'regex:/^[0-9]{12}$/D'],
        ], [
            'employee_details.*.name.required' => 'Enter the employee name.',
            'employee_details.*.father_name.required' => "Enter the father's name.",
            'employee_details.*.designation.required' => 'Enter the designation.',
            'employee_details.*.employee_number.required' => 'Enter the employee number.',
            'employee_details.*.birth_date.required' => 'Enter the date of birth.',
            'employee_aadhaar.*.required' => 'Enter a 12-digit Aadhaar number.',
        ]);
        if ($validator->fails() || $errors !== []) {
            throw ValidationException::withMessages($validator->errors()->getMessages() + $errors);
        }

        return collect($details)->map(fn (array $employee, int $memoId) => [
            ...$employee,
            'birth_date' => implode('.', array_reverse(explode('-', $employee['birth_date']))),
            'aadhaar' => $numbers[$memoId],
        ])->unique(fn (array $employee) => mb_strtoupper($employee['employee_number']))->values()->all();
    }

    private function rows(int $contractorId, Collection $memos, array $entered): Collection
    {
        $identifiers = $memos->pluck('employee_number')->filter(fn ($id) => filled($id))->map(fn (string $id) => trim($id))->unique();
        $hashes = $identifiers->map(fn (string $id) => OutsourcedStaffIdentifier::hash(OutsourcedStaffIdentifier::aadhaar($id)))->filter()->unique();
        $staffIds = collect($entered)->pluck('staff_id')->filter(fn ($id) => filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false)->unique();
        $staff = $this->staff->matchingRecallStaff($contractorId, $identifiers->all(), $hashes->all(), $staffIds->all())->keyBy('id');
        $byNumber = $staff->groupBy(fn (OutsourcedStaff $person) => mb_strtoupper($person->employee_id));
        $byAadhaar = $staff->groupBy('aadhaar_lookup_hash');
        $seen = [];
        $rows = [];

        foreach ($memos as $memo) {
            $identifier = trim((string) $memo->employee_number);
            $number = mb_strtoupper($identifier);
            $hash = OutsourcedStaffIdentifier::hash(OutsourcedStaffIdentifier::aadhaar($identifier));
            $matches = $byNumber->get($number, collect())->concat($hash ? $byAadhaar->get($hash, collect()) : [])->unique('id');
            $matched = $matches->count() === 1 ? $matches->first() : null;
            $fallbackNumber = $this->memoEmployeeNumber($memo, $hash !== null);
            $group = match (true) {
                $matched !== null => 'staff:'.$matched->id,
                filled($fallbackNumber) => 'employee:'.$number,
                default => 'memo:'.$memo->id,
            };
            if (isset($seen[$group])) {
                continue;
            }
            $seen[$group] = true;

            $overrides = (array) ($entered[$memo->id] ?? []);
            $selectedId = filter_var($overrides['staff_id'] ?? null, FILTER_VALIDATE_INT);
            $person = $matched ?? ($selectedId ? $staff->get($selectedId) : null);
            $profile = $this->profile($person);
            $details = array_filter($profile, fn ($value) => filled($value))
                + array_filter(Arr::only($overrides, self::FIELDS), fn ($value) => is_string($value) && filled($value))
                + ['name' => $memo->staff_name, 'employee_number' => $fallbackNumber] + $profile;
            $rows[$memo->id] = [
                'staff_id' => $person?->id, 'details' => $details, 'locked' => array_map(fn ($value) => filled($value), $profile),
                'invalid_staff' => $selectedId && $person === null,
            ];
        }

        return collect($rows);
    }

    private function profile(?OutsourcedStaff $person): array
    {
        $birthDate = $person?->date_of_birth;

        return [
            'name' => $person?->name, 'father_name' => $person?->father_name, 'designation' => $person?->designation,
            'employee_number' => $person?->employee_id, 'birth_date' => $birthDate && ! $birthDate->isFuture() ? $birthDate->toDateString() : null,
            'aadhaar' => OutsourcedStaffIdentifier::aadhaar($person?->aadhaar_number ?? ''),
        ];
    }

    private function memoEmployeeNumber(ServiceDeficiencyMemo $memo, bool $isAadhaar): ?string
    {
        $number = trim((string) $memo->employee_number);

        return $isAadhaar || preg_match('/^X{4}[\s-]*X{4}[\s-]*[0-9]{4}$/i', $number) ? null : $number;
    }
}
