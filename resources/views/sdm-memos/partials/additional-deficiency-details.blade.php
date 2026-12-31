<div x-cloak x-show="Object.keys(additionalDeficiencies).length && editingDeficiencies" x-ref="additionalDeficiencyEditor" data-additional-deficiency-editor class="flex flex-col gap-3">
@foreach($assessmentDeficiencyOptions as $option)
    @php
        $type = $option['value'];
        $name = "additional_deficiencies[$type]";
        $model = "additionalDeficiencies['$type']";
        $prefix = "additional-{$memo->id}-$type";
        $clause = $memo->serviceContract?->penaltyClauses->firstWhere('id', $option['clause_id']);
        $fields = match ($type) {
            'late_reporting' => ['booked_shift_from' => ['Booked shift from', 'time'], 'booked_shift_to' => ['Booked shift to', 'time'], 'actual_reporting_time' => ['Actual reporting time', 'time']],
            'overcharging' => ['overcharge_amount' => ['Overcharged amount (₹)', 'number']],
            'short_deployment' => ['shortfall_count' => ['Number of staff shortfalls', 'number']],
            default => [],
        };
    @endphp
    <template x-if="additionalDeficiencies['{{ $type }}']">
        <fieldset data-added-deficiency="{{ $type }}" class="flex flex-col gap-3 rounded-xl border border-emerald-200 bg-white p-4 dark:border-emerald-900 dark:bg-gray-900">
            <legend class="px-1 text-sm font-semibold">Added deficiency: {{ $option['label'] }}</legend>
            <input type="hidden" name="{{ $name }}[type]" value="{{ $type }}">
            @if($clause)
                <p class="text-xs text-gray-500 dark:text-gray-400">
                    {{ $clause->calculation_type->label() }}
                    @if($clause->wholeRupeeMaximum() !== null)
                        · maximum ₹{{ number_format($clause->wholeRupeeMaximum()) }}
                    @elseif($clause->base_amount !== null)
                        · base ₹{{ number_format((float) $clause->base_amount) }}
                    @endif
                </p>
                <div>
                    <x-input-label :for="$prefix.'-proposed-amount'" value="Proposed amount" required/>
                    <input id="{{ $prefix }}-proposed-amount" type="number" min="0" step="1" x-model="clauseAmounts['{{ $clause->id }}']" @input="updateClauseAmount('{{ $clause->id }}', $event.target.value, $event.target.validity.badInput)" :max="clauseMaximum('{{ $clause->id }}')" x-effect="$el.setCustomValidity(clauseAmountError('{{ $clause->id }}'))" :aria-invalid="!!clauseAmountError('{{ $clause->id }}')" aria-describedby="{{ $prefix }}-proposed-amount-error" required class="{{ $inputClass }} penalty-amount-input">
                    <x-penalty-amount-error :clause-id="$clause->id" :id="$prefix.'-proposed-amount-error'" />
                </div>
            @endif
            <div class="grid gap-3 md:grid-cols-3">
                @foreach($fields as $field => [$label, $inputType])
                    <div>
                        <x-input-label :for="$prefix.'-'.$field" :value="$label" required/>
                        <input id="{{ $prefix }}-{{ $field }}" name="{{ $name }}[{{ $field }}]" type="{{ $inputType }}" x-model="{{ $model }}.{{ $field }}" @input="updateDeficiency('{{ $type }}')" @if($inputType === 'number') min="{{ $field === 'shortfall_count' ? 1 : 0 }}" max="{{ $field === 'shortfall_count' ? '4294967295' : '9999999999.99' }}" step="{{ $field === 'overcharge_amount' ? '0.01' : 1 }}" @endif @if($field === 'actual_reporting_time') data-shift-start="{{ $name }}[booked_shift_from]" data-shift-end="{{ $name }}[booked_shift_to]" @endif required class="{{ $inputClass }}">
                    </div>
                @endforeach
                @if($type === 'public_complaint' && $memo->service_type === \App\Enums\SdmType::Ticketing)
                    <div><x-input-label :for="$prefix.'-number'" value="Public Complaint No." required/><input id="{{ $prefix }}-number" name="{{ $name }}[complaint_number]" x-model="{{ $model }}.complaint_number" maxlength="100" required class="{{ $inputClass }}"></div>
                    <input type="hidden" name="{{ $name }}[complaint_station_id]" value="{{ $memo->station_id }}">
                @endif
                @if($type === 'cash_check')
                    <div><x-input-label :for="$prefix.'-amount-type'" value="Mismatch type"/><select id="{{ $prefix }}-amount-type" name="{{ $name }}[amount_type]" x-model="{{ $model }}.amount_type" :required="!!{{ $model }}.amount" class="{{ $inputClass }}"><option value="">Select type</option><option value="excess">Excess</option><option value="short">Short</option></select></div>
                    @foreach(['amount' => 'Mismatch amount', 'hidden_cash_amount' => 'Hidden cash amount'] as $field => $label)
                        <div><x-input-label :for="$prefix.'-'.$field" :value="$label"/><input id="{{ $prefix }}-{{ $field }}" name="{{ $name }}[{{ $field }}]" type="number" data-integer="true" min="1" max="9999999999" step="1" x-model="{{ $model }}.{{ $field }}" @input="updateDeficiency('{{ $type }}')" @if($field === 'amount') :required="!{{ $model }}.hidden_cash_amount" @endif class="{{ $inputClass }}"></div>
                    @endforeach
                    @foreach(['tom_ccc_number' => ['TOM/CCC number', 'text'], 'end_of_shift_receipt_number' => ['End-of-shift receipt number', 'text'], 'check_date' => ['Check date', 'date'], 'check_time' => ['Check time', 'time']] as $field => [$label, $inputType])
                        <div><x-input-label :for="$prefix.'-'.$field" :value="$label"/><input id="{{ $prefix }}-{{ $field }}" name="{{ $name }}[{{ $field }}]" type="{{ $inputType }}" x-model="{{ $model }}.{{ $field }}" @if($field === 'check_date') max="{{ now()->toDateString() }}" data-required-with="{{ $name }}[check_time]" @elseif($field === 'check_time') data-required-with="{{ $name }}[check_date]" @else maxlength="100" @endif class="{{ $inputClass }}"></div>
                    @endforeach
                @endif
                <div class="md:col-span-3"><x-input-label :for="$prefix.'-remarks'" value="Remarks" :required="$type === 'other'"/><textarea id="{{ $prefix }}-remarks" name="{{ $name }}[remarks]" rows="2" x-model="{{ $model }}.remarks" @required($type === 'other') maxlength="5000" class="{{ $inputClass }}"></textarea></div>
            </div>
            <button type="button" @click="removeDeficiency('{{ $type }}')" class="self-start rounded-lg px-3 py-2 text-sm font-semibold text-rose-700 hover:bg-rose-50 dark:text-rose-300 dark:hover:bg-rose-950">Remove added deficiency</button>
        </fieldset>
    </template>
@endforeach
<div x-cloak x-show="additionalDeficiencies.public_complaint && @js($memo->service_type === \App\Enums\SdmType::Ticketing)">
    <x-input-label for="additional-deficiency-attachments" value="Supporting documents for public complaint" :required="$memo->attachments->isEmpty()"/>
    <input id="additional-deficiency-attachments" name="deficiency_attachments[]" type="file" multiple accept=".pdf,.jpg,.jpeg,.png" data-max-files="5" data-existing-attachments="{{ $memo->attachments->count() }}" data-max-file-size="10485760" :disabled="!additionalDeficiencies.public_complaint" @if($memo->attachments->isEmpty()) :required="!!additionalDeficiencies.public_complaint" @endif class="{{ $inputClass }} p-2">
    <p class="mt-1 text-xs text-gray-500">PDF, JPG or PNG, up to 10 MB each. Maximum five SDM attachments, including existing documents.</p>
</div>
<div class="flex flex-wrap items-center justify-end gap-3">
    <p class="text-xs text-emerald-800 dark:text-emerald-200">Click Done to update the proposed total and negative points.</p>
    <button type="button" @click="$nextTick(() => completeDeficiencies() && $nextTick(() => $refs.editAddedDeficiencies.focus()))" class="rounded-lg bg-emerald-700 px-5 py-2.5 text-sm font-semibold text-white hover:bg-emerald-800 focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:ring-offset-2 dark:focus:ring-offset-emerald-950">Done</button>
</div>
</div>
<div x-cloak x-show="Object.keys(additionalDeficiencies).length && !editingDeficiencies" class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-emerald-200 bg-white p-4 dark:border-emerald-900 dark:bg-gray-900">
    <p role="status" class="text-sm text-emerald-800 dark:text-emerald-200">Changes updated.</p>
    {{-- <button type="button" x-ref="editAddedDeficiencies" @click="editingDeficiencies = true; $nextTick(() => $refs.additionalDeficiencyEditor.querySelector('input:not([type=hidden]), textarea')?.focus())" class="rounded-lg border border-emerald-700 px-4 py-2 text-sm font-semibold text-emerald-800 hover:bg-emerald-100 focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:ring-offset-2 dark:border-emerald-500 dark:text-emerald-200 dark:hover:bg-emerald-900/50 dark:focus:ring-offset-emerald-950">Edit added deficiencies</button> --}}
</div>
@foreach($errors->getMessages() as $key => $messages)
    @if(str_starts_with($key, 'additional_deficiencies') || str_starts_with($key, 'deficiency_attachments'))
        <x-input-error :messages="$messages"/>
    @endif
@endforeach
<p x-cloak x-show="Object.keys(additionalDeficiencies).length" class="text-xs text-emerald-800 dark:text-emerald-200">Added deficiencies and their details will be saved with the SDM when you forward it.</p>
