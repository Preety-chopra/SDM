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

final class ContractorOutsourcedStaffSeedService
{
    public const WORKBOOKS = [
        'Outsourced AWPO Staff.xlsx' => [
            'Army Welfare Placement Organisation', 'AWPO',
            ['REG. NO.', 'NAME', "FATHER'S NAME", 'DAY', 'MONTH', 'YEAR', 'AADHAAR NO.', 'CATEGORY', 'GENDER', 'DESG.', 'EXISTING EPC NO.', 'VERIFICATION STATUS', 'CONTRACTOR AGENCY'],
        ],
        'Outsourced Bimla Staff.xlsx' => [
            'Bimla Enterprises', 'Bimla Enterprises',
            ['EMP ID', 'Name of Employee', "Father's/Husband's Name", 'DD', 'MM', 'YY', 'Aadhaar No.', 'Category', 'Gender', 'Desig.', 'Entry Permit Card No.', 'VERIFICATION STATUS', 'CONTRACTOR AGENCY'],
        ],
        'Outsourced Brady Staff.xlsx' => [
            'Brady Services Private Ltd.', 'BRADY',
            ['Emp ID', 'Name of Employee', "Father's name", 'DD', 'MM', 'YYYY', 'Aadhar No.', 'Category', 'Gender', 'Designation', 'EPC Card No', 'VERIFICATION STATUS', 'CONTRACTOR AGENCY'],
        ],
        'Outsourced Cyclops CFA Staff.xlsx' => [
            'Cyclops Security and Allied Services Pvt. Ltd.', 'Cyclops',
            ['Emp ID', 'Name', "Father's Name/Husband's Name", 'DD', 'MM', 'YYYY', 'AADHAR NO', 'CATEGORY', 'Gender', '', "Entry Permit\nCard No.", 'VERIFICATION STATUS', 'Police Verification Status'],
        ],
        'Outsourced Good Year Staff.xlsx' => [
            'Good Year Security Service', 'Good Year',
            ['EMP.ID', 'NAME', "FATHER'S NAME", 'D', 'M', 'Y', 'AADHAR NO.', 'CATEGORY', 'GENDER', 'DESIGNATION', 'ENTRY  PERMIT CARD NO.', 'Status', 'CONTRACTOR AGENCY'],
        ],
        'Outsourced JMD Staff.xlsx' => [
            'JMD Consultants Global Pvt. Ltd.', 'JMD Consultants Global Pvt Ltd',
            ['EMP ID', 'NAME OF EMPLOYEE', "FATHER'S NAME OF EMPLOYEE", 'DATE', 'MONTH', 'YEAR', 'ADHAR NUMBER OF EMPLOYEE', 'Category', 'GENDER OF EMPLOYEE', 'DESIGNATION OF EMPLOYEE', 'ENTRY PERMIT CARD NUMBER', 'PCC STATUS', 'contractor agency'],
        ],
        'Outsourced KORE Staff.xlsx' => [
            'Kore Security Services', 'KORE',
            ['Employee ID', 'Name of Employee', 'Father’s Name', 'DD', 'MM', 'YYYY', 'Aadhar No.', 'Category', 'Gender', 'Designation', 'EPC Card No. (Validity Date)', 'Competency Card No. (Not Applicable For TOM)', 'CONTRACTOR AGENCY'],
        ],
        'OUTSOURCED NCES STAFF.xlsx' => [
            'NCES (Nuvision Commercial & Escort Services)', 'NCES',
            ['EMP. ID', 'Name', "Father's Name", 'DOB', '', '', 'Aadhaar Card no.', 'CATEGORY', 'Gender', 'DESIGNATION OF EMPLOYEE', 'Entry Permit Card No.', 'Verification status', 'CONTRACTOR AGENCY'],
        ],
    ];

    public function __construct(
        private OutsourcedStaffWorkbookReader $reader,
        private MasterDataRepositoryInterface $masterData,
        private OutsourcedStaffRepositoryInterface $staff,
        private AuditService $audit,
    ) {}

    public function seed(array $paths): array
    {
        $result = ['created' => 0, 'skipped' => 0, 'conflicts' => 0, 'invalid_aadhaar' => 0, 'by_contractor' => [], 'warnings' => []];
        $rows = $this->prepareRows($paths, $result);
        $employeeIdentities = [];
        $aadhaarIdentities = [];
        foreach ($rows as $row) {
            $employeeIdentities[$row['employee']][$row['identity']] = true;
            if ($row['aadhaar'] !== null) {
                $aadhaarIdentities[$row['aadhaar']][$row['identity']] = true;
            }
        }

        return DB::transaction(function () use ($rows, $result, $employeeIdentities, $aadhaarIdentities): array {
            $contractors = $this->masterData->contractors()->keyBy(fn ($contractor): string => mb_strtolower(trim($contractor->name)));
            $agencyNames = array_column(self::WORKBOOKS, 1, 0);
            $contractorIds = [];
            foreach (array_keys($result['by_contractor']) as $name) {
                $agency = $agencyNames[$name];
                $contractor = $contractors->get(mb_strtolower($name)) ?? $contractors->get(mb_strtolower($agency));
                if ($contractor === null && $agency === 'AWPO') {
                    $contractor = $contractors->get('awpo/cyclops');
                }
                if ($contractor === null) {
                    $this->fail("Contractor {$name} ({$agency}) must exist before importing its staff.");
                }
                $contractorIds[$name] = $contractor->id;
            }

            $employees = [];
            $aadhaars = [];
            foreach ($this->staff->identifiersForUpdate() as $member) {
                $employees[mb_strtolower(trim($member->employee_id))] = true;
                $normalized = OutsourcedStaffIdentifier::aadhaar($member->aadhaar_number ?? '');
                if ($normalized !== null) {
                    $aadhaars[OutsourcedStaffIdentifier::hash($normalized)] = true;
                }
            }

            foreach ($rows as $row) {
                $contractor = $row['contractor'];
                $employee = $row['employee'];
                $aadhaar = $row['aadhaar'];
                $conflict = count($employeeIdentities[$employee]) > 1 || ($aadhaar !== null && count($aadhaarIdentities[$aadhaar]) > 1);
                if ($conflict) {
                    $result['conflicts']++;
                    $result['by_contractor'][$contractor]['conflicts']++;
                    $result['warnings'][] = "{$row['location']}: conflicting source identifiers; skipped for review.";
                }
                if ($conflict || isset($employees[$employee]) || ($aadhaar !== null && isset($aadhaars[$aadhaar]))) {
                    $result['skipped']++;
                    $result['by_contractor'][$contractor]['skipped']++;

                    continue;
                }

                $attributes = [...$row['attributes'], 'contractor_id' => $contractorIds[$contractor]];
                $member = $this->staff->save(null, $attributes);
                $this->audit->record($member, null, 'outsourced_staff.seeded', after: Arr::only($attributes, [
                    'employee_id', 'contractor_id', 'designation', 'verification_status', 'is_active',
                ]));
                $employees[$employee] = true;
                if ($aadhaar !== null) {
                    $aadhaars[$aadhaar] = true;
                }
                $result['created']++;
                $result['by_contractor'][$contractor]['created']++;
            }

            return $result;
        });
    }

    private function prepareRows(array $paths, array &$result): array
    {
        $prepared = [];
        $rules = Arr::except(OutsourcedStaffRules::rules(), ['contractor_id']);
        foreach ($paths as $path) {
            $filename = basename($path);
            if (! isset(self::WORKBOOKS[$filename])) {
                $this->fail("Unsupported contractor staff workbook: {$filename}.");
            }
            [$contractor, $expectedAgency, $headers] = self::WORKBOOKS[$filename];
            $result['by_contractor'][$contractor] = ['created' => 0, 'skipped' => 0, 'conflicts' => 0, 'invalid_aadhaar' => 0];
            try {
                $rows = $this->reader->read($path, $headers);
            } catch (ValidationException $exception) {
                $this->fail("{$filename}: ".$exception->getMessage());
            }
            foreach ($rows as $row) {
                $location = $filename.' row '.$row['number'];
                [$employeeId, $name, $father, $day, $month, $year, $aadhaar, $category, $gender, $designation, $permit, $verification, $agency] = $row['values'];
                if (mb_strtolower($agency) !== mb_strtolower($expectedAgency)) {
                    $this->fail("{$location}: unexpected contractor agency.");
                }
                if (! ctype_digit($day) || ! ctype_digit($month) || ! ctype_digit($year) || ! checkdate((int) $month, (int) $day, (int) $year)) {
                    $this->fail("{$location}: invalid date of birth.");
                }
                $normalized = OutsourcedStaffIdentifier::aadhaar($aadhaar);
                if ($aadhaar !== '' && $normalized === null) {
                    $result['invalid_aadhaar']++;
                    $result['by_contractor'][$contractor]['invalid_aadhaar']++;
                    $result['warnings'][] = "{$location}: invalid Aadhaar; left blank for new staff.";
                }
                // The KORE column contains competency card numbers, not police verification status.
                if ($expectedAgency === 'KORE') {
                    $verification = '';
                }
                $attributes = array_map(fn ($value) => $value === '' ? null : $value, [
                    'employee_id' => $employeeId, 'name' => $name, 'father_name' => $father,
                    'date_of_birth' => sprintf('%04d-%02d-%02d', $year, $month, $day),
                    'aadhaar_number' => $normalized, 'category' => $category, 'gender' => $gender,
                    'designation' => $designation, 'entry_permit_number' => $permit, 'verification_status' => $verification,
                    'is_active' => true,
                ]);
                $validator = Validator::make($attributes, $rules);
                if ($validator->fails()) {
                    $this->fail("{$location}: ".$validator->errors()->first());
                }
                $employee = mb_strtolower($employeeId);
                $hash = OutsourcedStaffIdentifier::hash($normalized);
                $prepared[] = [
                    'contractor' => $contractor, 'location' => $location, 'attributes' => $validator->validated(),
                    'employee' => $employee, 'aadhaar' => $hash,
                    'identity' => json_encode([$contractor, $employee, $hash], JSON_THROW_ON_ERROR),
                ];
            }
        }

        return $prepared;
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
