@foreach($memo->serviceContract->penaltyClauses as $index => $clause)
    @php
        $prefillItem = $prefillAssessmentItems->get($clause->id);
        $itemName = isset($assessmentName) ? "{$assessmentName}[items][$index]" : "items[$index]";
        $itemKey = isset($assessmentKey) ? "$assessmentKey.items.$index" : "items.$index";
        $itemId = "assessment-{$memo->id}-clause-{$clause->id}";
        $maximum = $clause->wholeRupeeMaximum();
        $isMaximumClause = $clause->calculation_type === \App\Enums\PenaltyCalculationType::Maximum;
        $prefillAmount = data_get($prefillItem, 'proposed_amount');
        $prefillAmount = $prefillAmount === null ? null : $clause->wholeRupeeProposal((float) $prefillAmount);
    @endphp
    <article
        class="rounded-xl border border-emerald-200 bg-white p-4 dark:border-emerald-900 dark:bg-gray-900"
        x-cloak
        x-show="selectedClauses.includes('{{ $clause->id }}')"
    >
        <label class="flex items-start gap-3">
            <input type="checkbox" value="{{ $clause->id }}" x-model="selectedClauses" class="mt-1 rounded border-gray-300 text-emerald-700">
            <span>
                <strong x-text="clauseLabel('{{ $clause->id }}', @js($clause->description))">{{ $assessmentClauseLabels[$clause->id] ?? $clause->description }}</strong>
                <span class="mt-1 block text-xs text-gray-500">
                    @if($isMaximumClause && $maximum !== null)
                        Up to {{ number_format($maximum) }}
                    @else
                        {{ $clause->calculation_type->label() }}
                        @if($maximum !== null) · maximum ₹{{ number_format($maximum) }}
                        @elseif($clause->base_amount !== null) · base ₹{{ number_format((float) $clause->base_amount) }}
                        @endif
                    @endif
                </span>
            </span>
        </label>
        <div class="mt-3 grid gap-3 md:grid-cols-3" x-show="selectedClauses.includes('{{ $clause->id }}')">
            <input type="hidden" name="{{ $itemName }}[contract_penalty_clause_id]" value="{{ $clause->id }}" :disabled="!selectedClauses.includes('{{ $clause->id }}')">
            @if($clause->calculation_type === \App\Enums\PenaltyCalculationType::PerDayPerWorker)
                <div><x-input-label :for="$itemId.'-days'" value="Days"/><input id="{{ $itemId }}-days" name="{{ $itemName }}[calculation_inputs][days]" data-integer="true" type="number" min="0" value="{{ old("$itemKey.calculation_inputs.days", data_get($prefillItem, 'calculation_inputs.days')) }}" data-calculation-clause="{{ $clause->id }}" data-calculation-field="days" @input="updateCalculation('{{ $clause->id }}', 'days', $event.target.value)" class="{{ $inputClass }}" :disabled="!selectedClauses.includes('{{ $clause->id }}')"></div>
                <div><x-input-label :for="$itemId.'-workers'" value="Workmen"/><input id="{{ $itemId }}-workers" name="{{ $itemName }}[calculation_inputs][workers]" data-integer="true" type="number" min="0" value="{{ old("$itemKey.calculation_inputs.workers", data_get($prefillItem, 'calculation_inputs.workers')) }}" data-calculation-clause="{{ $clause->id }}" data-calculation-field="workers" @input="updateCalculation('{{ $clause->id }}', 'workers', $event.target.value)" class="{{ $inputClass }}" :disabled="!selectedClauses.includes('{{ $clause->id }}')"></div>
            @elseif($clause->calculation_type === \App\Enums\PenaltyCalculationType::FixedPlusCost)
                <div><x-input-label :for="$itemId.'-additional-cost'" value="Loss/damage cost"/><input id="{{ $itemId }}-additional-cost" name="{{ $itemName }}[calculation_inputs][additional_cost]" type="number" min="0" step="1" value="{{ old("$itemKey.calculation_inputs.additional_cost", $wholeAmountInput(data_get($prefillItem, 'calculation_inputs.additional_cost'))) }}" data-calculation-clause="{{ $clause->id }}" data-calculation-field="additional_cost" @input="updateCalculation('{{ $clause->id }}', 'additional_cost', $event.target.value)" class="{{ $inputClass }}" :disabled="!selectedClauses.includes('{{ $clause->id }}')"></div>
            @endif
            <div>
                <x-input-label :for="$itemId.'-amount'" value="Proposed amount" required/>
                <input id="{{ $itemId }}-amount" name="{{ $itemName }}[proposed_amount]" type="number" min="0" step="1" value="{{ old("$itemKey.proposed_amount", $wholeAmountInput($prefillAmount)) }}" data-clause-amount="{{ $clause->id }}" x-model="clauseAmounts['{{ $clause->id }}']" @input="updateClauseAmount('{{ $clause->id }}', $event.target.value, $event.target.validity.badInput)" :max="clauseMaximum('{{ $clause->id }}')" x-effect="$el.setCustomValidity(clauseAmountError('{{ $clause->id }}'))" :aria-invalid="!!clauseAmountError('{{ $clause->id }}')" aria-describedby="{{ $itemId }}-amount-error" class="{{ $inputClass }} penalty-amount-input" :disabled="!selectedClauses.includes('{{ $clause->id }}')" :required="selectedClauses.includes('{{ $clause->id }}')">
                <x-penalty-amount-error :clause-id="$clause->id" :id="$itemId.'-amount-error'" />
            </div>
            <div class="md:col-span-3"><x-input-label :for="$itemId.'-remarks'" value="Remarks (optional)"/><x-remarks-input id="{{ $itemId }}-remarks" name="{{ $itemName }}[justification]" rows="2" class="{{ $inputClass }}" ::disabled="!selectedClauses.includes('{{ $clause->id }}')" :value="old($itemKey.'.justification', data_get($prefillItem, 'justification'))" /></div>
        </div>
    </article>
@endforeach
<button
    type="button"
    data-add-assessment-clause
    x-cloak
    x-show="! showAllClauses"
    @click="showAllClauses = true"
    :aria-expanded="showAllClauses"
    class="self-start rounded-lg border border-emerald-700 px-4 py-2 text-sm font-semibold text-emerald-800 hover:bg-emerald-100 focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:ring-offset-2 dark:border-emerald-500 dark:text-emerald-200 dark:hover:bg-emerald-900/50 dark:focus:ring-offset-emerald-950"
>{{ $addClausesLabel }}</button>
<div x-cloak x-show="showAllClauses" @click.outside="showAllClauses = false" @keydown.escape.prevent.stop="showAllClauses = false" class="flex max-h-80 flex-col gap-1 overflow-y-auto rounded-xl border border-emerald-200 bg-white p-2 shadow-lg dark:border-emerald-900 dark:bg-gray-900" aria-label="Available deficiencies">
    <template x-for="option in availableDeficiencies" :key="option.value">
        <button type="button" @click="const form = $event.currentTarget.closest('form'); addDeficiency(option.value); $nextTick(() => form.querySelector('[data-added-deficiency=' + option.value + '] input:not([type=hidden]), [data-added-deficiency=' + option.value + '] textarea')?.focus())" class="rounded-lg px-3 py-2 text-left text-sm text-gray-900 hover:bg-emerald-50 focus:outline-none focus:ring-2 focus:ring-emerald-500 dark:text-gray-100 dark:hover:bg-emerald-950" x-text="option.label"></button>
    </template>
    <p x-show="availableDeficiencies.length === 0" class="p-3 text-sm text-gray-500">All available deficiencies have been selected.</p>
    <button type="button" @click="showAllClauses = false" class="self-end rounded-lg px-3 py-2 text-sm font-semibold text-emerald-800 dark:text-emerald-200">Close list</button>
</div>
@include('sdm-memos.partials.additional-deficiency-details')
