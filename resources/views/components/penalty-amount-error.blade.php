@props(['clauseId', 'id'])

<p
    id="{{ $id }}"
    x-cloak
    x-show="clauseAmountError('{{ $clauseId }}')"
    x-text="clauseAmountError('{{ $clauseId }}')"
    role="status"
    class="mt-2 text-sm text-red-600 dark:text-red-400"
></p>
