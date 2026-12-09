<?php

namespace App\Http\Controllers;

use App\Http\Requests\TableOutputRequest;
use App\Services\TableOutputService;
use App\Support\TableWorkbook;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TableOutputController extends Controller
{
    public function __construct(private TableOutputService $outputs) {}

    public function __invoke(TableOutputRequest $request): Response|StreamedResponse
    {
        $table = $request->safe()->only(['title', 'columns', 'rows']);
        $format = $request->validated('format');
        $this->outputs->recordOutput($table, $request->user(), $format);

        if ($format === 'print') {
            return response()->view('tables.print', ['table' => $table])
                ->header('Cache-Control', 'private, no-store');
        }

        return response()->streamDownload(
            fn () => $this->outputs->writeWorkbook($table, 'php://output'),
            'table.xlsx',
            ['Content-Type' => TableWorkbook::MIME, 'Cache-Control' => 'private, no-store'],
        );
    }
}
