<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Summary of SDM — CMC</title>
    @vite(['resources/css/app.css', 'resources/css/cmc-sdm-summary-print.css', 'resources/js/app.js'])
</head>
<body class="cmc-sdm-summary-print bg-white p-5 font-sans text-gray-950" x-data="cmcSdmSummary(@js(['months' => $summary['months'], 'print' => true]))">
    <nav aria-label="Print controls" class="mb-5 flex gap-3 print:hidden">
        <button type="button" @click="window.print()" class="rounded-xl bg-emerald-700 px-4 py-2 text-sm font-bold text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-emerald-500">Print summary</button>
    </nav>
    <main class="flex flex-col gap-4">
        <h1 class="text-2xl font-black">Summary of SDM — CMC</h1>
        <p class="text-sm">Submitted months: {{ implode(', ', $summary['months']) }} · Generated {{ $summary['generated_at']->format('d M Y H:i T') }}</p>
        <p class="text-sm">SDM types: {{ implode(', ', $summary['type_labels']) }}</p>
        <x-cmc-sdm-summary-table :summary="$summary" />
        <x-cmc-sdm-summary-notes :summary="$summary" />
    </main>
</body>
</html>
