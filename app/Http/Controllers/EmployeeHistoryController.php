<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Http\Requests\EmployeeHistoryRequest;
use App\Http\Requests\EmployeeHistorySuggestionRequest;
use App\Models\ServiceDeficiencyMemo;
use App\Services\EmployeeHistoryService;
use App\Services\MasterDataService;
use App\Support\CmcSdmTableRow;
use App\Support\EmployeeHistoryWorkbook;
use App\Support\TablePagination;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EmployeeHistoryController extends Controller
{
    public function __construct(private EmployeeHistoryService $history, private MasterDataService $masterData) {}

    public function index(EmployeeHistoryRequest $request, TablePagination $pagination): View
    {
        $filters = $request->safe()->only(['contractor_id', 'employee_number', 'serial_number', ...array_keys(CmcSdmTableRow::ASSESSMENT_COLUMNS)]);
        $report = $request->filled('employee_number')
            ? $this->history->workingRecord($request->filled('contractor_id') ? (int) $filters['contractor_id'] : null, $filters['employee_number'], $filters['serial_number'] ?? null)
            : null;

        $working = $report === null ? [] : $this->history->filterWorkingRecord($report, $filters);
        $report = $working['report'] ?? null;

        return view('employee-history.index', [
            ...($report === null ? $this->history->search($filters, highlightStaffProposal: $request->user()->hasAnyRole(UserRole::cmcReviewers())) : []),
            ...$working,
            'filters' => $filters, 'report' => $report,
            'records' => $report?->paginate($request->integer('page', 1), ['path' => $request->url(), 'query' => [...$filters, ...$request->only('sort', 'direction'), 'per_page' => $pagination->perPage]], $pagination->perPage),
            'contractors' => $this->masterData->contractors(), 'memo' => null,
        ]);
    }

    public function employeeNumbers(EmployeeHistorySuggestionRequest $request): JsonResponse
    {
        return response()->json($this->history->employeeNumberSuggestions(
            $request->validated('term'),
            $request->filled('contractor_id') ? $request->integer('contractor_id') : null,
        ))->header('Cache-Control', 'private, no-store');
    }

    public function download(EmployeeHistoryRequest $request, EmployeeHistoryWorkbook $workbook): StreamedResponse
    {
        $number = $request->validated('employee_number');
        $report = $this->history->reportForExport($request->integer('contractor_id'), $number, $request->user());
        abort_if($report === null, 404);
        $filename = Str::slug($number);

        return response()->streamDownload(
            fn () => $workbook->write($report, 'php://output'),
            ($filename === '' ? 'employee-history' : 'employee-history-'.$filename).'.xlsx',
            ['Content-Type' => EmployeeHistoryWorkbook::MIME, 'Cache-Control' => 'private, no-store'],
        );
    }

    public function print(EmployeeHistoryRequest $request): Response
    {
        $report = $this->history->reportForPrint(
            $request->integer('contractor_id'), $request->validated('employee_number'),
            $request->user(), $request->validated('serial_number'),
        );
        abort_if($report === null, 404);

        return response()->view('employee-history.print', ['report' => $report])
            ->header('Cache-Control', 'private, no-store');
    }

    public function assessments(EmployeeHistoryRequest $request): View
    {
        return view('employee-history.index', [
            ...$this->history->search(
                $request->safe()->only(['contractor_id', 'employee_number', 'serial_number', ...array_keys(CmcSdmTableRow::ASSESSMENT_COLUMNS)]),
                highlightStaffProposal: $request->user()->hasAnyRole(UserRole::cmcReviewers()),
            ),
            'contractors' => $this->masterData->contractors(),
            'memo' => null,
        ]);
    }

    public function show(EmployeeHistoryRequest $request, ServiceDeficiencyMemo $sdmMemo): View
    {
        Gate::authorize('viewEmployeeHistory', ServiceDeficiencyMemo::class);
        Gate::authorize('view', $sdmMemo);

        return view('employee-history.index', [
            ...$this->history->forMemo($sdmMemo, $request->user()->hasAnyRole(UserRole::cmcReviewers()), $request->validated('serial_number'), $request->safe()->only(array_keys(CmcSdmTableRow::ASSESSMENT_COLUMNS))),
            'memo' => $sdmMemo,
        ]);
    }
}
