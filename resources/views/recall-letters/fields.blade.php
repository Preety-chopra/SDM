<div class="grid gap-4 md:grid-cols-[1fr_12rem]">
    <div class="grid gap-1">
        <x-input-label for="letter_number" value="Letter number" />
        @if (isset($numberTemplate))
            <x-text-input id="letter_number" name="letter_number" maxlength="255" :value="old('letter_number', $letterNumber)" x-model="letterNumber" />
        @else
            <x-text-input id="letter_number" name="letter_number" maxlength="255" :value="old('letter_number', $letterNumber)" required />
        @endif
        <x-input-error :messages="$errors->get('letter_number')" />
    </div>
    <div class="grid gap-1">
        <x-input-label for="letter_date" value="Letter date" />
        <x-text-input id="letter_date" type="date" name="letter_date" :value="old('letter_date', $letterDate)" required />
        <x-input-error :messages="$errors->get('letter_date')" />
    </div>
</div>
<div class="grid gap-1">
    <x-input-label for="copy_to" value="Copy to" />
    <textarea id="copy_to" name="copy_to" rows="3" maxlength="5000" class="w-full rounded-md border-gray-300 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">{{ old('copy_to', $copyTo) }}</textarea>
    <x-input-error :messages="$errors->get('copy_to')" />
</div>
