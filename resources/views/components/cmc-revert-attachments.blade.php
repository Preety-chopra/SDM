@props(['id'])

<fieldset class="flex flex-col gap-2">
    <legend class="text-sm font-semibold text-gray-900 dark:text-gray-100">Include CMC attachments in this revert?</legend>
    <p class="text-xs text-gray-600 dark:text-gray-300">Included files will be available to Line reviewers. Previously shared files remain available.</p>
    @foreach(['0' => 'No', '1' => 'Yes'] as $value => $label)
        <label for="{{ $id }}-{{ $value }}" class="flex items-center gap-2 text-sm text-gray-800 dark:text-gray-200">
            <input id="{{ $id }}-{{ $value }}" type="radio" name="include_cmc_attachments" value="{{ $value }}" required @checked(old('action') === 'return_to_line' && (string) old('include_cmc_attachments') === (string) $value) class="border-gray-300 text-amber-700 focus:ring-amber-500 dark:border-gray-600 dark:bg-gray-900">
            {{ $label }}
        </label>
    @endforeach
    <x-input-error :messages="old('action') === 'return_to_line' ? $errors->get('include_cmc_attachments') : []" />
</fieldset>
