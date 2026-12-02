<fieldset x-data="recallLetterEmployee(@js($employee), {{ $memoId }}, @js(route('recall-letters.staff-lookup', $contract)))"
    class="grid min-w-0 gap-3 rounded-lg border border-gray-200 p-4 dark:border-gray-700">
    <legend class="px-1 text-sm font-semibold text-gray-900 dark:text-gray-100">{{ $employee['details']['name'] ?: 'Employee details' }}</legend>
    @if (!$employee['staff_id'])
        <div class="grid gap-1">
            <x-input-label for="recall-lookup-{{ $memoId }}" value="Find by employee number or Aadhaar" />
            <div class="flex flex-wrap items-center gap-2">
                <x-text-input id="recall-lookup-{{ $memoId }}" x-model="identifier" @keydown.enter.prevent="lookup"
                    maxlength="100" autocomplete="off" class="min-w-0 flex-1 text-sm" />
                <x-secondary-button x-on:click="lookup" x-bind:disabled="loading || !identifier.trim()">Look up employee</x-secondary-button>
            </div>
            <p x-cloak x-show="message" x-text="message" role="status" class="text-sm text-gray-600 dark:text-gray-300"></p>
        </div>
    @endif
    <input type="hidden" name="employee_details[{{ $memoId }}][staff_id]" value="{{ $employee['staff_id'] }}" x-bind:value="staffId">
    <x-input-error :messages="$errors->get('employee_details.'.$memoId.'.staff_id')" />
    <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        @foreach (['name' => 'Employee name', 'father_name' => "Father's name", 'designation' => 'Designation', 'employee_number' => 'Employee number', 'birth_date' => 'Date of birth'] as $field => $label)
            <div class="grid min-w-0 gap-1">
                <x-input-label for="recall-{{ $memoId }}-{{ $field }}" :value="$label" />
                <x-text-input id="recall-{{ $memoId }}-{{ $field }}" name="employee_details[{{ $memoId }}][{{ $field }}]"
                    :type="$field === 'birth_date' ? 'date' : 'text'" :value="$employee['details'][$field]" :readonly="$employee['locked'][$field]"
                    x-model="details.{{ $field }}" x-bind:readonly="locked.{{ $field }}" class="min-w-0 text-sm" required />
                <x-input-error :messages="$errors->get('employee_details.'.$memoId.'.'.$field)" />
            </div>
        @endforeach
        <div class="grid min-w-0 gap-1">
            <x-input-label for="recall-{{ $memoId }}-aadhaar" value="Aadhaar number" />
            <x-text-input id="recall-{{ $memoId }}-aadhaar" name="employee_aadhaar[{{ $memoId }}]" :value="$employee['details']['aadhaar']"
                :disabled="$employee['locked']['aadhaar']" x-model="details.aadhaar" x-bind:disabled="locked.aadhaar"
                maxlength="30" inputmode="numeric" autocomplete="off" class="min-w-0 text-sm" required />
            <x-input-error :messages="$errors->get('employee_aadhaar.'.$memoId)" />
        </div>
    </div>
</fieldset>
