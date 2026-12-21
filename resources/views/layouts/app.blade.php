<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ $title ?? config('app.name', 'SDM Workspace') }}</title>

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @stack('styles')
    </head>
    <body class="font-sans antialiased">
        <x-table-output />
        <div data-app-shell x-data="appShell" @keydown.escape.window="mobileOpen = false" class="min-h-screen bg-gray-50 dark:bg-gray-900">
            <div
                @if ($showSidebar) :class="collapsed ? 'md:pl-20' : 'md:pl-72'" @endif
                @class(['min-h-screen', 'transition-all duration-300' => $showSidebar])
            >
                @include('layouts.navigation', ['showSidebar' => $showSidebar])

                @isset($header)
                    <div class="border-b border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800">
                        <div class="mx-auto flex max-w-7xl flex-wrap items-center gap-4 px-4 py-5 sm:px-6 lg:px-8">
                            <div data-page-heading class="min-w-0 flex-1">{{ $header }}</div>
                        </div>
                    </div>
                @endisset

                <main @if(! app(\App\Support\TablePagination::class)->selectable) data-table-page-size-disabled @endif>{{ $slot }}</main>
            </div>
        </div>

        @can('viewAny', \App\Models\Feedback::class)
            @if(session('new_feedback_count'))
                <x-feedback-notification :count="session('new_feedback_count')" />
            @endif
        @else
            <x-feedback-dialog />
        @endcan

        @if(request()->routeIs('sdm-memos.*'))
            <x-sdm-action-feedback />
        @endif

        @if(session('pending_sdm_summary') && auth()->user()->can('viewAny', \App\Models\ServiceDeficiencyMemo::class))
            @php
                $user = auth()->user();
                $showUrgentSdmCount = ! $user->hasRole(\App\Enums\UserRole::StationManager->value);
                $showLineRevertedSdmCount = $showUrgentSdmCount && $user->hasRole(\App\Enums\UserRole::AssistantManager->value);
                $pendingSdmParameters = match (true) {
                    $user?->hasRole(\App\Enums\UserRole::CmcTeamLead->value) => ['category' => \App\Enums\CmcTeamLeadMemoCategory::PendingStaffAssignment->value],
                    $user?->hasRole(\App\Enums\UserRole::ManagerOperations->value) => ['category' => \App\Enums\AmCmcMemoCategory::ReceivedFromLines->value, 'received_tab' => \App\Enums\AmCmcReceivedSdmTab::Pending->value],
                    default => ['category' => 'pending_action'],
                };
            @endphp
            <x-modal name="pending-sdm-summary" :show="true" :maxWidth="$showUrgentSdmCount && ! $showLineRevertedSdmCount ? 'lg' : '2xl'" focusable>
                <section role="dialog" aria-modal="true" aria-labelledby="pending-sdm-title" aria-describedby="pending-sdm-description" class="p-6 sm:p-7">
                    <div class="flex items-start justify-between gap-4">
                        <div class="min-w-0">
                            <p class="text-xs font-bold uppercase tracking-[0.16em] text-amber-700 dark:text-amber-400">{{ $showUrgentSdmCount ? 'Your pending queue' : 'Station Manager (Line)' }}</p>
                            <h2 id="pending-sdm-title" class="mt-1 text-xl font-black text-gray-950 dark:text-white">{{ $showUrgentSdmCount ? 'Pending SDMs awaiting your action' : 'Your SDM summary' }}</h2>
                            {{-- <p id="pending-sdm-description" class="mt-1 text-sm text-gray-600 dark:text-gray-300">{{ $showUrgentSdmCount ? 'Only SDMs pending at your level. Urgent SDMs are included in the total.' : 'Pending SDMs include reverted SDMs awaiting your action.' }}</p> --}}
                        </div>
                        <button type="button" x-on:click="$dispatch('close')" aria-label="Close pending SDMs" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-gray-300 text-xl font-bold text-gray-600 transition hover:bg-gray-100 focus:outline-none focus:ring-2 focus:ring-emerald-500 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700">&times;</button>
                    </div>

                    <div @class(['mt-5 grid grid-cols-1 gap-4', 'sm:grid-cols-2' => $showUrgentSdmCount && ! $showLineRevertedSdmCount, 'sm:grid-cols-3' => ! $showUrgentSdmCount || $showLineRevertedSdmCount])>
                        <x-sdm-summary-card label="Pending SDMs" :count="session('pending_sdm_summary.total')" :parameters="$pendingSdmParameters" />
                        @if($showUrgentSdmCount)
                            <x-sdm-summary-card label="Urgent SDMs" :count="session('pending_sdm_summary.urgent')" :parameters="['category' => 'urgent_pending_action']" urgent />
                            @if($showLineRevertedSdmCount)
                                <x-sdm-summary-card label="Reverted SDMs" :count="session('pending_sdm_summary.reverted', 0)" :parameters="['category' => 'reverted']" />
                            @endif
                        @else
                            @foreach(['transferred' => 'Transferred SDMs', 'reverted' => 'Reverted SDMs'] as $category => $label)
                                <x-sdm-summary-card :label="$label" :count="session('pending_sdm_summary.'.$category, 0)" :parameters="['category' => $category]" />
                            @endforeach
                        @endif
                    </div>

                    <div class="mt-6 flex justify-end">
                        <button type="button" x-on:click="$dispatch('close')" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700 transition hover:bg-gray-50 focus:outline-none focus:ring-2 focus:ring-emerald-500 dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700">Dismiss</button>
                    </div>
                </section>
            </x-modal>
        @endif
    </body>
</html>
