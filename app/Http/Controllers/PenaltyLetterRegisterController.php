<?php

namespace App\Http\Controllers;

use App\Http\Requests\PenaltyLetterRegisterRequest;
use App\Services\PenaltyLetterRegisterService;
use App\Support\TableWorkbook;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PenaltyLetterRegisterController extends Controller
{
    public function __construct(private PenaltyLetterRegisterService $register) {}

    public function index(PenaltyLetterRegisterRequest $request): Response
    {
        return response()->view('penalty-letters.index', $this->register->listing($request->criteria(), $request->user()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function download(PenaltyLetterRegisterRequest $request, TableWorkbook $workbook): StreamedResponse
    {
        $criteria = $request->criteria();
        $table = $this->register->report($criteria, $request->user(), 'exported');

        return response()->streamDownload(
            fn () => $workbook->write($table, 'php://output'), $criteria['tab'].'-sdms.xlsx',
            ['Content-Type' => TableWorkbook::MIME, 'Cache-Control' => 'private, no-store'],
        );
    }

    public function print(PenaltyLetterRegisterRequest $request): Response
    {
        $table = $this->register->report($request->criteria(), $request->user(), 'printed');

        return response()->view('tables.print', ['table' => $table])->header('Cache-Control', 'private, no-store');
    }
}
