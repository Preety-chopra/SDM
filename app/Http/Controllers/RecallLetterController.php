<?php

namespace App\Http\Controllers;

use App\Enums\UserPermission;
use App\Http\Requests\RecallLetterFilterRequest;
use App\Http\Requests\RecallLetterStaffLookupRequest;
use App\Http\Requests\SaveRecallLetterRequest;
use App\Models\RecallLetter;
use App\Models\ServiceContract;
use App\Services\RecallLetterService;
use App\Support\RecallLetterContent;
use App\Support\RecallLetterWord;
use App\Support\RecallLetterWorkbook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RecallLetterController extends Controller
{
    public function __construct(private RecallLetterService $letters) {}

    public function index(RecallLetterFilterRequest $request): View
    {
        return view('recall-letters.index', $this->letters->index(
            $request->validated(), $request->user()->can(UserPermission::ManageRecallLetters->value),
        ));
    }

    public function create(RecallLetterFilterRequest $request, ServiceContract $contract): View
    {
        return view('recall-letters.create', $this->letters->prepare($contract, $request->validated(), (array) $request->old('employee_details', [])));
    }

    public function lookupStaff(RecallLetterStaffLookupRequest $request, ServiceContract $contract): JsonResponse
    {
        return response()->json($this->letters->lookupStaff($contract, $request->validated()))
            ->header('Cache-Control', 'private, no-store');
    }

    public function store(SaveRecallLetterRequest $request, ServiceContract $contract): RedirectResponse
    {
        $letter = $this->letters->generate($contract, $request->user(), $request->validated());

        return to_route('recall-letters.show', $letter)->with('status', 'Recall letter generated.');
    }

    public function show(RecallLetter $letter): View
    {
        return view('recall-letters.show', ['letter' => $letter, 'content' => new RecallLetterContent($letter)]);
    }

    public function update(SaveRecallLetterRequest $request, RecallLetter $letter): RedirectResponse
    {
        $this->letters->update($letter, $request->user(), $request->validated());

        return to_route('recall-letters.show', $letter)->with('status', 'Recall letter updated.');
    }

    public function print(Request $request, RecallLetter $letter): View
    {
        return view('recall-letters.print', ['content' => $this->letters->output($letter, $request->user(), 'print')]);
    }

    public function download(Request $request, RecallLetter $letter, string $format, RecallLetterWord $word, RecallLetterWorkbook $excel): StreamedResponse
    {
        if ($format === 'docx') {
            Gate::authorize(UserPermission::ManageRecallLetters->value);
        }

        $writer = $format === 'docx' ? $word : $excel;
        $content = $this->letters->output($letter, $request->user(), $format);

        return response()->streamDownload(
            fn () => $writer->write($content, 'php://output'),
            'recall-letter-'.$letter->id.'.'.$format,
            ['Content-Type' => $writer::MIME, 'Cache-Control' => 'private, no-store'],
        );
    }
}
