<?php

namespace App\Http\Controllers;

use App\Http\Requests\CmcSdmSummaryRequest;
use App\Services\CmcSdmSummaryService;
use App\Support\CmcSdmSummaryWorkbook;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CmcSdmSummaryController extends Controller
{
    public function __construct(private CmcSdmSummaryService $summary) {}

    public function download(CmcSdmSummaryRequest $request, CmcSdmSummaryWorkbook $workbook): StreamedResponse
    {
        $report = $this->summary->forMonths($request->summaryMonths(), $request->summaryTypes());
        $this->summary->recordReportAccess($report, $request->user(), 'exported');

        return response()->streamDownload(
            fn () => $workbook->write($report, 'php://output'), 'cmc-sdm-summary.xlsx',
            ['Content-Type' => CmcSdmSummaryWorkbook::MIME, 'Cache-Control' => 'private, no-store'],
        );
    }

    public function print(CmcSdmSummaryRequest $request): Response
    {
        $report = $this->summary->forMonths($request->summaryMonths(), $request->summaryTypes());
        $this->summary->recordReportAccess($report, $request->user(), 'printed');

        return response()->view('dashboard.cmc-sdm-summary-print', ['summary' => $report])
            ->header('Cache-Control', 'private, no-store');
    }
}
