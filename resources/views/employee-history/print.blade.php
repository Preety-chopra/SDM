<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Employee history — {{ $report->details['number'] }}</title>
    @vite(['resources/css/app.css', 'resources/css/employee-history-print.css', 'resources/js/app.js'])
</head>
<body class="employee-history-print bg-white p-4 font-sans text-gray-950" x-data x-init="$nextTick(() => window.print())">
    <nav aria-label="Print controls" class="mb-4 flex gap-3 print:hidden">
        <button type="button" @click="window.print()" class="rounded-lg bg-emerald-700 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-emerald-600">Print records</button>
    </nav>
    <main>
        @include('employee-history.working-record', ['printing' => true])
    </main>
</body>
</html>
