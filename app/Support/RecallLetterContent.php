<?php

namespace App\Support;

use App\Models\RecallLetter;

final class RecallLetterContent
{
    public const SUBJECT = 'Sub- Discrepancies while working at TOM/TVM/CCC/ other locations';

    public const REFERENCE = 'Ref- SDM/AFT Report/Special Report/Public Complaint etc';

    public const INTRO = 'Based on the deficiencies, competent authority has recommended the following action to be taken at your end. If any discrepancy/mismatch found in the details mentioned below, it may be brought to the notice of the undersigned.';

    public const HEADINGS = ['SN', "Operator's Name", "Father's Name", 'Designation', 'Emp. No.', 'Date Of Birth', 'Aadhaar No.', 'Recommended Action'];

    public const COLUMN_PERCENT = [5, 13, 14, 13, 10, 11, 14, 20];

    public const ACTION = "As per clause 14.0 of Employer's Requirement of the contract";

    public const CLOSING = 'The applicable penalties will be sent separately through Complaint & Penalty Letters. Above named employees of your company may be redeployed somewhere else other than DMRC according to all statutory rules and by laws.';

    public const REPORT = 'Action taken report may please furnished to this office at the earliest.';

    public const SIGNATORY = '(AM/TO-2 & CMC)';

    public const COPY_TO = "All Dy HODs/Ops/Line-For kind information please\nAll Mgr/AM/Ops/Line-For kind information please\nAll Concerned SMs/ASMs- For kind information please";

    public readonly string $recipient;

    public readonly string $agreement;

    public readonly string $date;

    public function __construct(public readonly RecallLetter $letter)
    {
        $this->recipient = preg_match('~^M/s\.?\s~i', $letter->agency_name) ? $letter->agency_name : 'M/s '.$letter->agency_name;
        $this->agreement = '(Contract Agreements : '.$letter->contract_number.')';
        $this->date = 'Date: '.$letter->letter_date->format('d-m-Y');
    }

    public function rows(): iterable
    {
        foreach ($this->letter->employees as $index => $employee) {
            yield [(string) ($index + 1), $employee['name'], $employee['father_name'], $employee['designation'],
                $employee['employee_number'], $employee['birth_date'], $employee['aadhaar'], self::ACTION];
        }
    }
}
