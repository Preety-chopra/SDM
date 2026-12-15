<?php

namespace App\Http\Controllers;

use App\Models\MemoApprovalAttachment;
use App\Models\ServiceDeficiencyMemo;
use App\Services\MemoTimelineService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MemoApprovalAttachmentController extends Controller
{
    public function download(Request $request, ServiceDeficiencyMemo $sdmMemo, MemoApprovalAttachment $attachment, MemoTimelineService $timeline): StreamedResponse
    {
        Gate::authorize('view', $sdmMemo);
        abort_unless($attachment->approval()->where('memo_id', $sdmMemo->id)->exists(), 404);
        abort_unless($timeline->visibleApprovals($sdmMemo, $request->user())->contains('id', $attachment->memo_approval_id), 404);

        return Storage::disk('local')->download($attachment->storage_path, $attachment->original_name);
    }
}
