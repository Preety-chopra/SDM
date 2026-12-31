@props(['value' => null, 'suggestedAction' => null, 'requiredActions' => null])

@php
    $selectedAction = old('staff_action', $value);
    if (in_array($selectedAction, \App\Enums\StaffAction::FINAL_WARNINGS, true)) {
        $selectedAction = 'final_warning';
    }
@endphp

<div {{ $attributes }}>
    <x-input-label for="staff_action" value="Proposed action on staff" :required="$requiredActions !== ''"/>
    <select id="staff_action" name="staff_action" class="mt-1 block w-full rounded-md border-gray-300 shadow-sm focus:border-emerald-500 focus:ring-emerald-500 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100" required @if($requiredActions !== null) data-required-actions="{{ $requiredActions }}" @endif aria-describedby="staff-action-help">
        @foreach(['warning' => 'Warning', 'final_warning' => 'Final Warning', 'recall' => 'Recall'] as $optionValue => $label)
            <option value="{{ $optionValue }}" @selected($selectedAction === $optionValue)>{{ $label }}</option>
        @endforeach
    </select>
    <p id="staff-action-help" class="mt-1 text-xs text-emerald-800 dark:text-emerald-200">
        @if($suggestedAction !== null)
            Suggested action: {{ $suggestedAction }} based on previously approved points and final warnings. You may change this before forwarding.
        @else
            Current proposed action: {{ str($value)->headline() }}. Changes are saved when you forward or approve this SDM.
        @endif
    </p>
    <x-input-error :messages="$errors->get('staff_action')" class="mt-2"/>
</div>
