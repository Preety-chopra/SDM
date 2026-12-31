<?php

namespace App\Services;

use App\Contracts\Repositories\MasterDataRepositoryInterface;
use App\Contracts\Repositories\OutsourcedStaffRepositoryInterface;
use App\Support\OutsourcedStaffIdentifier;
use App\Support\OutsourcedStaffRules;
use App\Support\OutsourcedStaffWorkbookReader;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class SkmOutsourcedStaffSeedService
{
    private const CONTRACTOR_NAME = 'SKM Contractor & Services Pvt. Ltd.';

    public function __construct(
        private OutsourcedStaffWorkbookReader $reader,
        private MasterDataRepositoryInterface $masterData,
        private OutsourcedStaffRepositoryInterface $staff,
        private AuditService $audit,
    ) {}

    public function seed(string $path): array
    {
        $rows = $this->prepareRows($this->reader->read($path));

        return DB::transaction(function () use ($rows): array {
            $contractor = $this->masterData->contractors()->first(fn ($contractor): bool => mb_strtolower($contractor->name) === mb_strtolower(self::CONTRACTOR_NAME));
            if ($contractor === null) {
                $this->fail('The SKM contractor must exist before its staff can be updated.');
            }

            $existing = $this->staff->findByEmployeeIdsForUpdate(array_keys($rows))
                ->keyBy(fn ($member): string => mb_strtolower($member->employee_id));
            $result = ['created' => 0, 'updated' => 0, 'unchanged' => 0];
            $auditFields = ['employee_id', 'contractor_id', 'designation', 'verification_status', 'is_active'];

            foreach ($rows as $key => $row) {
                $attributes = $row['attributes'];
                $member = $existing->get($key);
                if ($member === null) {
                    $member = $this->staff->save(null, [...$attributes, 'contractor_id' => $contractor->id, 'is_active' => true]);
                    $this->audit->record($member, null, 'outsourced_staff.seeded', after: $member->only($auditFields));
                    $result['created']++;

                    continue;
                }
                if ($member->contractor_id !== $contractor->id) {
                    $this->fail("Row {$row['number']}: employee ID belongs to a different contractor.");
                }

                // Retain the established employee ID, and do not re-encrypt an unchanged Aadhaar value.
                unset($attributes['employee_id']);
                if (isset($attributes['aadhaar_number']) && $member->aadhaar_number === $attributes['aadhaar_number']) {
                    unset($attributes['aadhaar_number']);
                }
                $before = $member->only($auditFields);
                if (! $member->fill($attributes)->isDirty()) {
                    $result['unchanged']++;

                    continue;
                }

                $member = $this->staff->save($member, $attributes);
                $this->audit->record($member, null, 'outsourced_staff.updated', $before, [
                    ...$member->only($auditFields),
                    'changed_fields' => array_keys($member->getChanges()),
                ]);
                $result['updated']++;
            }

            return $result;
        });
    }

    private function prepareRows(array $rows): array
    {
        $prepared = [];
        $rules = Arr::except(OutsourcedStaffRules::rules(), ['contractor_id', 'is_active']);

        foreach ($rows as $row) {
            $number = $row['number'];
            [$employeeId, $name, $father, $day, $month, $year, $aadhaar, $category, $gender, $designation, $permit, $verification, $agency] = $row['values'];
            $key = mb_strtolower($employeeId);
            if (isset($prepared[$key])) {
                $this->fail("Row {$number}: duplicate employee ID in the workbook.");
            }
            if (! in_array(mb_strtolower($agency), ['', 'skm', mb_strtolower(self::CONTRACTOR_NAME)], true)) {
                $this->fail("Row {$number}: the workbook must contain only SKM staff.");
            }
            if (! ctype_digit($day) || ! ctype_digit($month) || ! ctype_digit($year)
                || ! checkdate((int) $month, (int) $day, (int) $year)) {
                $this->fail("Row {$number}: invalid date of birth.");
            }
            $normalizedAadhaar = OutsourcedStaffIdentifier::aadhaar($aadhaar);
            if ($aadhaar !== '' && $normalizedAadhaar === null) {
                $this->fail("Row {$number}: invalid Aadhaar.");
            }

            $attributes = array_filter([
                'employee_id' => $employeeId, 'name' => $name, 'father_name' => $father,
                'date_of_birth' => sprintf('%04d-%02d-%02d', $year, $month, $day),
                'aadhaar_number' => $normalizedAadhaar, 'category' => $category, 'gender' => $gender,
                'designation' => $designation, 'entry_permit_number' => $permit, 'verification_status' => $verification,
            ], fn ($value): bool => $value !== null && $value !== '');
            $validator = Validator::make($attributes, $rules);
            if ($validator->fails()) {
                $this->fail("Row {$number}: ".$validator->errors()->first());
            }
            $prepared[$key] = ['number' => $number, 'attributes' => $validator->validated()];
        }

        return $prepared;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
