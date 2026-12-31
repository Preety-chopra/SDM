@if($memo->attachments->isNotEmpty() || $sharedCmcApprovalAttachments->isNotEmpty() || auth()->user()->can('uploadAttachments', $memo))
    <section class="rounded-2xl border border-gray-200 bg-white p-6 shadow-sm dark:border-gray-700 dark:bg-gray-800">
        <h3 class="font-semibold">Attachments</h3>
        <div class="mt-3 flex flex-col gap-2">
            @foreach($memo->attachments as $attachment)
                <a class="text-emerald-700 hover:underline" href="{{ route('sdm-memos.attachments.download',[$memo,$attachment]) }}">{{ $attachment->original_name }}</a>
            @endforeach
            @foreach($sharedCmcApprovalAttachments as $attachment)
                <a class="text-emerald-700 hover:underline" href="{{ route('sdm-memos.workflow-evidence.download', [$memo, $attachment]) }}">{{ $attachment->original_name }}</a>
            @endforeach
        </div>
        @can('uploadAttachments', $memo)
            <div class="mt-4 flex flex-col gap-3">
                <div>
                    <x-input-label for="review-attachments" value="Upload supporting documents" />
                    <input id="review-attachments" form="memo-attachments-{{ $memo->id }}" type="file" name="attachments[]" multiple required accept=".pdf,.jpg,.jpeg,.png" data-max-files="5" data-existing-attachments="{{ $memo->attachments->count() }}" data-max-file-size="10485760" aria-describedby="review-attachments-help" class="mt-2 block w-full text-sm text-gray-700 file:mr-4 file:rounded-md file:border-0 file:bg-emerald-50 file:px-4 file:py-2 file:font-semibold file:text-emerald-700 dark:text-gray-200 dark:file:bg-emerald-950 dark:file:text-emerald-300" />
                    <p id="review-attachments-help" class="mt-2 text-sm text-gray-500 dark:text-gray-400">PDF, JPG or PNG, up to 10 MB each. Maximum five attachments per SDM, including existing documents.</p>
                    <x-input-error :messages="$errors->get('attachments')" class="mt-2" />
                    @foreach($errors->get('attachments.*') as $messages)
                        <x-input-error :messages="$messages" class="mt-2" />
                    @endforeach
                </div>
                <div><x-primary-button form="memo-attachments-{{ $memo->id }}">Upload documents</x-primary-button></div>
            </div>
        @endcan
    </section>
@endif
