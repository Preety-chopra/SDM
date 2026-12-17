<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $table['title'] }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body data-table-print @class(['table-output-print bg-white p-5 font-sans text-gray-950', 'penalty-letter-print' => request()->routeIs('penalty-letters.print')]) x-data x-init="$nextTick(() => window.print())">
    <nav class="mb-5 print:hidden" aria-label="Print controls">
        <button type="button" @click="window.print()" class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-500">Print table</button>
    </nav>
    <main data-table-pagination-ignore>
        <h1 class="mb-2 text-xl font-bold">{{ $table['title'] }}</h1>
        <p class="mb-4 text-sm">{{ $table['scope'] ?? 'Displayed rows only' }} · {{ count($table['rows']) }} rows · {{ count($table['columns']) }} selected columns</p>
        <table class="w-full text-left text-sm">
            <thead><tr>@foreach($table['columns'] as $column)<th scope="col" class="px-3 py-2">{{ $column }}</th>@endforeach</tr></thead>
            <tbody>
                @forelse($table['rows'] as $row)
                    <tr>@foreach($row as $value)<td class="whitespace-pre-wrap break-words px-3 py-2 align-top">{{ $value }}</td>@endforeach</tr>
                @empty
                    <tr><td colspan="{{ count($table['columns']) }}" class="px-3 py-4">No rows to display.</td></tr>
                @endforelse
            </tbody>
        </table>
    </main>
</body>
</html>
