<?php

namespace App\Services;

use App\Contracts\Repositories\RecallLetterRepositoryInterface;
use App\Models\RecallLetter;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use App\Support\RecallLetterContent;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RecallLetterService
{
    public function __construct(
        private RecallLetterRepositoryInterface $letters,
        private RecallLetterStaffService $staff,
        private AuditService $audit,
    ) {}

    public function index(array $filters, bool $canManage): array
    {
        $filters = array_filter($filters);
        $queue = ($canManage ? $this->letters->pendingQueue($filters) : collect())->groupBy('contractor_id')
            ->map(fn (Collection $agencyMemos) => $agencyMemos
                ->groupBy(fn (ServiceDeficiencyMemo $memo) => $memo->serviceContract->contract_group.':'.$memo->serviceContract->contract_number)
                ->map(fn (Collection $contractMemos) => [
                    'contract' => $contractMemos->sortByDesc('serviceContract.version')->first()->serviceContract,
                    'employees' => $this->roster($contractMemos),
                ])->sortBy('contract.contract_number'));

        return [
            'agencies' => $canManage ? $this->letters->pendingAgencies($filters) : collect(),
            'queue' => $queue,
            'filters' => $filters,
            'dates' => Arr::only($filters, ['date_from', 'date_to']),
            'letters' => $this->letters->history()->appends($filters),
        ];
    }

    public function prepare(ServiceContract $contract, array $filters, array $entered): array
    {
        $sequence = $this->letters->nextSequence($contract);

        return [
            'contract' => $contract,
            'filters' => array_filter($filters),
            'employees' => $this->staff->preview($contract->contractor_id, $this->letters->pendingMemos($contract, $filters), $entered),
            'suggestedNumber' => $this->number($contract, $contract->contractor->code, $sequence),
            'numberTemplate' => $this->number($contract, '{agency_code}', $sequence),
            'letterDate' => today()->toDateString(),
            'copyTo' => RecallLetterContent::COPY_TO,
        ];
    }

    public function lookupStaff(ServiceContract $contract, array $data): array
    {
        $memos = $this->letters->pendingMemos($contract, Arr::only($data, ['date_from', 'date_to']));
        abort_unless($memos->contains('id', $data['memo_id']), 404);

        return $this->staff->lookup($contract->contractor_id, $data['staff_identifier']);
    }

    public function generate(ServiceContract $contract, User $actor, array $data): RecallLetter
    {
        return DB::transaction(function () use ($contract, $actor, $data): RecallLetter {
            // One lock protects the agency's editable numbers and all its contract-version sequences.
            $agency = $this->letters->lockAgency($contract->contractor_id);
            $dates = array_filter(Arr::only($data, ['date_from', 'date_to']));
            $memos = $this->letters->pendingMemos($contract, $dates, lock: true);
            if ($memos->isEmpty()) {
                throw ValidationException::withMessages(['contract' => $dates
                    ? 'There are no outstanding approved recalls for this contract in the selected dates.'
                    : 'There are no outstanding approved recalls for this contract.']);
            }

            $sequence = $this->letters->nextSequence($contract);
            $code = filled($agency->code) ? $agency->code : ($data['agency_code'] ?? null);
            $address = filled($agency->address) ? $agency->address : ($data['agency_address'] ?? null);
            $errors = [];
            if (blank($code)) {
                $errors['agency_code'] = 'Enter the contractor agency code.';
            }
            if (blank($address)) {
                $errors['agency_address'] = 'Enter the agency address to complete the letter.';
            }
            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }
            $number = $data['letter_number'] ?? null;
            if ($number === null || $number === ($data['suggested_number'] ?? null)) {
                $number = $this->number($contract, $code, $sequence);
            }
            $this->ensureUniqueNumber($agency->id, $number);
            $employees = $this->staff->complete($agency->id, $memos, $data['employee_details'] ?? [], $data['employee_aadhaar'] ?? []);

            $letter = $this->letters->create([
                'contractor_id' => $agency->id, 'contract_group' => $contract->contract_group, 'sequence' => $sequence,
                'letter_number' => $number, 'letter_date' => $data['letter_date'] ?? today()->toDateString(),
                'agency_name' => $this->fullName($agency->name, $code), 'agency_address' => $address, 'contract_number' => $contract->contract_number,
                'employees' => $employees,
                'copy_to' => array_key_exists('copy_to', $data) ? $data['copy_to'] : RecallLetterContent::COPY_TO,
            ], $memos->modelKeys());
            $this->audit->record($letter, $actor, 'recall_letter.generated', after: [
                'contractor_id' => $agency->id, 'contract_group' => $contract->contract_group, 'sequence' => $sequence,
                'letter_number' => $number, 'letter_date' => $letter->letter_date->toDateString(), 'memo_count' => $memos->count(),
                ...$dates,
            ]);

            return $letter;
        }, 3);
    }

    public function update(RecallLetter $letter, User $actor, array $data): void
    {
        DB::transaction(function () use ($letter, $actor, $data): void {
            $this->letters->lockAgency($letter->contractor_id);
            $letter = $this->letters->lockLetter($letter->id);
            $this->ensureUniqueNumber($letter->contractor_id, $data['letter_number'], $letter->id);
            $fields = ['letter_number', 'letter_date', 'copy_to'];
            $before = $letter->only($fields);
            $this->letters->update($letter, $data);
            if ($letter->wasChanged($fields)) {
                $this->audit->record($letter, $actor, 'recall_letter.updated', $before, $letter->only($fields));
            }
        }, 3);
    }

    public function output(RecallLetter $letter, User $actor, string $format): RecallLetterContent
    {
        $this->audit->record($letter, $actor, $format === 'print' ? 'recall_letter.print_requested' : 'recall_letter.exported', after: [
            'format' => $format,
            'employee_count' => count($letter->employees),
        ]);

        return new RecallLetterContent($letter);
    }

    private function fullName(string $name, ?string $code): string
    {
        if (filled($code) && preg_match('/^'.preg_quote($code, '/').'\s*\((.+)\)$/iu', $name, $matches)) {
            return $matches[1];
        }

        return $name;
    }

    private function number(ServiceContract $contract, ?string $code, int $sequence): ?string
    {
        return filled($code)
            ? 'No. DMRC/Ops/'.$code.' ('.$contract->contract_number.')/Action/'.today()->year.'/'.$sequence
            : null;
    }

    private function ensureUniqueNumber(int $agencyId, string $number, ?int $except = null): void
    {
        if ($this->letters->numberExists($agencyId, $number, $except)) {
            throw ValidationException::withMessages(['letter_number' => 'This agency already has a letter with this number. Enter a different number.']);
        }
    }

    private function employeeGroups(Collection $memos): Collection
    {
        // Older SDMs without an employee number remain identifiable by SDM.
        return $memos->groupBy(function (ServiceDeficiencyMemo $memo): string {
            $number = mb_strtoupper(trim((string) $memo->employee_number));

            return $number === '' ? 'memo:'.$memo->id : 'employee:'.$number;
        });
    }

    private function roster(Collection $memos): Collection
    {
        return $this->employeeGroups($memos)->map(fn (Collection $employeeMemos) => [
            'name' => $employeeMemos->first()->staff_name,
            'employee_number' => $employeeMemos->first()->employee_number,
            'approved_at' => $employeeMemos->max('latestAssessment.approved_at'),
        ]);
    }
}
