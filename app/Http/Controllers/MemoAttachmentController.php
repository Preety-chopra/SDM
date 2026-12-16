<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreMemoAttachmentRequest;
use App\Models\MemoAttachment;
use App\Models\ServiceDeficiencyMemo;
use App\Services\MemoTimelineService;
use App\Services\ServiceDeficiencyMemoService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MemoAttachmentController extends Controller
{
    public function __construct(private ServiceDeficiencyMemoService $memos) {}

    public function store(StoreMemoAttachmentRequest $request, ServiceDeficiencyMemo $sdmMemo): RedirectResponse
    {
        $this->memos->uploadAttachments($sdmMemo, $request->user(), $request->validated('attachments'));

        return to_route('sdm-memos.show', $sdmMemo)->with('status', 'Supporting documents uploaded.');
    }

    public function download(Request $request, ServiceDeficiencyMemo $sdmMemo, MemoAttachment $attachment, MemoTimelineService $timeline): StreamedResponse
    {
        Gate::authorize('view', $sdmMemo);
        abort_unless($attachment->memo_id === $sdmMemo->id, 404);
        abort_unless($timeline->visibleAttachments($sdmMemo, $request->user())->contains('id', $attachment->id), 404);

        return Storage::disk('local')->download($attachment->storage_path, $attachment->original_name);
    }

    public function destroy(Request $request, ServiceDeficiencyMemo $sdmMemo, MemoAttachment $attachment, MemoTimelineService $timeline): RedirectResponse
    {
        Gate::authorize('update', $sdmMemo);
        abort_unless($attachment->memo_id === $sdmMemo->id, 404);
        abort_unless($timeline->visibleAttachments($sdmMemo, $request->user())->contains('id', $attachment->id), 404);
        $this->memos->deleteAttachment($attachment, $request->user());

        return back()->with('status', 'Attachment removed.');
    }
}
