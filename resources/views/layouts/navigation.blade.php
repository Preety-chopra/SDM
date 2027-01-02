@php
    $isStationController = Auth::user()->isStationController();
    $canReviewFeedback = Auth::user()->can('viewAny', \App\Models\Feedback::class);
@endphp

@if ($showSidebar)
    <div x-cloak x-show="mobileOpen" x-transition.opacity class="fixed inset-0 z-40 bg-gray-950/50 md:hidden" @click="mobileOpen = false" aria-hidden="true"></div>

    <aside
    data-app-sidebar
    x-cloak
    :class="{
        'w-72': ! collapsed || mobileOpen,
        'w-20': collapsed && ! mobileOpen,
        'translate-x-0': mobileOpen,
        '-translate-x-full': ! mobileOpen,
    }"
    class="fixed inset-y-0 left-0 z-50 flex flex-col border-r border-gray-200 bg-white shadow-xl transition-all duration-300 md:translate-x-0 md:shadow-none dark:border-gray-700 dark:bg-gray-800"
>
    <div class="relative flex h-16 shrink-0 items-center border-b border-gray-200 px-3 pr-14 dark:border-gray-700">
        <a x-show="! collapsed || mobileOpen" x-transition.opacity href="{{ route('dashboard') }}" class="group flex min-w-0 items-center gap-3 rounded-lg focus:outline-none focus:ring-2 focus:ring-emerald-500">
            <x-application-logo class="h-10 w-12 shrink-0 transition-transform group-hover:scale-105" />
            <span x-show="! collapsed || mobileOpen" x-transition.opacity class="min-w-0">
                <span class="block truncate text-sm font-black tracking-tight text-gray-950 dark:text-white">SDM Workspace</span>
                {{-- <span class="block truncate text-xs text-gray-500 dark:text-gray-400">Deficiency management</span> --}}
            </span>
        </a>
        <button type="button" @click="mobileOpen = false" class="absolute right-3 top-3 rounded-lg p-2 text-gray-500 hover:bg-gray-100 md:hidden dark:text-gray-300 dark:hover:bg-gray-700">
            <span class="sr-only">Close sidebar</span>
            <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18 18 6M6 6l12 12" /></svg>
        </button>
        <button data-sidebar-toggle type="button" @click="toggleSidebar" :title="collapsed ? 'Expand sidebar' : 'Collapse sidebar'" :aria-label="collapsed ? 'Expand sidebar' : 'Collapse sidebar'" class="absolute right-3 top-3 hidden h-10 w-10 items-center justify-center rounded-lg text-gray-500 transition hover:bg-gray-100 focus:outline-none focus:ring-2 focus:ring-emerald-500 md:inline-flex dark:text-gray-300 dark:hover:bg-gray-700">
            <svg class="h-5 w-5 transition-transform" :class="collapsed ? 'rotate-180' : ''" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="m15 18-6-6 6-6" /></svg>
        </button>
    </div>

    <nav class="flex flex-1 flex-col gap-1 overflow-y-auto p-3" aria-label="Main navigation">
        @php
            $baseClasses = 'group flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-semibold transition focus:outline-none focus:ring-2 focus:ring-emerald-500';
            $activeClasses = 'bg-emerald-100 text-emerald-900 dark:bg-emerald-950 dark:text-emerald-200';
            $idleClasses = 'text-gray-600 hover:bg-gray-100 hover:text-gray-950 dark:text-gray-300 dark:hover:bg-gray-700 dark:hover:text-white';
        @endphp

        @unless ($isStationController)
            <a href="{{ route('dashboard') }}" title="Dashboard" class="{{ $baseClasses }} {{ request()->routeIs('dashboard') ? $activeClasses : $idleClasses }}">
                <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M3 11.5 12 4l9 7.5M5.5 10v10h13V10M9 20v-6h6v6" /></svg>
                <span x-show="! collapsed || mobileOpen" x-transition.opacity>Dashboard</span>
            </a>
        @endunless

        @can('viewAny', \App\Models\ServiceDeficiencyMemo::class)
            <a href="{{ route('sdm-memos.index', ['acknowledge_notifications' => 1]) }}" title="Service Deficiency Memo (SDM)" class="relative {{ $baseClasses }} {{ request()->routeIs('sdm-memos.*') ? $activeClasses : $idleClasses }}">
                <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M7 3.5h8l4 4V20a1 1 0 0 1-1 1H7a2 2 0 0 1-2-2V5.5a2 2 0 0 1 2-2ZM14 3v5h5M9 12h6M9 16h6" /></svg>
                <span x-show="! collapsed || mobileOpen" x-transition.opacity class="flex-1">Service Deficiency Memo (SDM)</span>
                @if ($pendingMemoCount > 0)
                    <span
                        data-memo-notification-count="{{ $pendingMemoCount }}"
                        :class="collapsed && ! mobileOpen ? 'absolute right-1 top-1' : 'ml-auto'"
                        class="inline-flex min-w-5 items-center justify-center rounded-full bg-red-600 px-1.5 py-0.5 text-xs font-bold leading-none text-white shadow-sm"
                        aria-label="{{ $pendingMemoCount }} {{ Str::plural('memo', $pendingMemoCount) }} awaiting your action"
                    >{{ $pendingMemoCount > 99 ? '99+' : $pendingMemoCount }}</span>
                @endif
            </a>
            @php
                $sdmSubmenus = match (true) {
                    Auth::user()->hasAnyRole([\App\Enums\UserRole::StationManager, \App\Enums\UserRole::AssistantManager]) => [
                        '' => 'All SDMs',
                        'pending' => 'Pending SDMs',
                        'transferred' => 'Transferred SDMs',
                    ],
                    Auth::user()->hasRole(\App\Enums\UserRole::ManagerOperations) => [
                        '' => 'All SDMs',
                        \App\Enums\AmCmcMemoCategory::ReceivedFromLines->value => 'SDMs Received From Line Managers',
                        \App\Enums\AmCmcMemoCategory::ForwardedToSmCmc->value => \App\Enums\AmCmcMemoCategory::ForwardedToSmCmc->label(),
                        \App\Enums\AmCmcMemoCategory::ProcessedByCmc->value => 'SDMs Processed By CMC',
                        \App\Enums\AmCmcMemoCategory::ApprovedByDgmCmc->value => 'SDMs Approved By Dy. HOD/CMC',
                    ],
                    Auth::user()->hasRole(\App\Enums\UserRole::CmcTeamLead) => [
                        \App\Enums\CmcTeamLeadMemoCategory::PendingStaffAssignment->value => \App\Enums\CmcTeamLeadMemoCategory::PendingStaffAssignment->label(),
                        \App\Enums\CmcTeamLeadMemoCategory::AssignedToStaff->value => \App\Enums\CmcTeamLeadMemoCategory::AssignedToStaff->label(),
                        \App\Enums\CmcTeamLeadMemoCategory::ProcessedByStaff->value => \App\Enums\CmcTeamLeadMemoCategory::ProcessedByStaff->label(),
                        \App\Enums\AmCmcMemoCategory::ApprovedByDgmCmc->value => \App\Enums\AmCmcMemoCategory::ApprovedByDgmCmc->label(),
                    ],
                    Auth::user()->hasRole(\App\Enums\UserRole::CmcStaff) => [
                        '' => 'All SDMs',
                        'pending' => 'Pending SDMs',
                        'processed' => 'Processed SDMs',
                    ],
                    default => [],
                };
                if (! Auth::user()->hasRole(\App\Enums\UserRole::DeputyGeneralManager)) {
                    $sdmSubmenus['reverted'] = 'Reverted SDMs';
                }
                $currentSdmCategory = request()->query('category') ?? '';
                if (Auth::user()->hasRole(\App\Enums\UserRole::CmcTeamLead)
                    && ! Auth::user()->hasRole(\App\Enums\UserRole::ManagerOperations)
                    && $currentSdmCategory === \App\Enums\AmCmcMemoCategory::ReceivedFromLines->value
                    && request()->query('received_tab') === \App\Enums\AmCmcReceivedSdmTab::Pending->value) {
                    $currentSdmCategory = \App\Enums\CmcTeamLeadMemoCategory::PendingStaffAssignment->value;
                }
            @endphp
            @if ($sdmSubmenus)
                <ul x-show="! collapsed || mobileOpen" class="flex flex-col gap-1 border-l border-gray-200 pl-5 dark:border-gray-700" aria-label="SDM submenus">
                    @foreach ($sdmSubmenus as $memoCategory => $memoLabel)
                        @php
                            $isCurrentMemoCategory = request()->routeIs('sdm-memos.index')
                                && ($currentSdmCategory === $memoCategory
                                    || ($memoCategory === 'pending' && in_array(request()->query('category'), ['pending_action', 'urgent_pending_action'], true)));
                        @endphp
                        <li>
                            <a
                                href="{{ route('sdm-memos.index', $memoCategory === '' ? ['acknowledge_notifications' => 1] : ['category' => $memoCategory]) }}"
                                title="{{ $memoLabel }}"
                                @if ($isCurrentMemoCategory) aria-current="page" @endif
                                class="{{ $baseClasses }} {{ $isCurrentMemoCategory ? $activeClasses : $idleClasses }}"
                            >
                                <span class="flex-1">{{ $memoLabel }}</span>
                                @if (array_key_exists($memoCategory, $unreadMemoCounts))
                                    <span
                                        data-sdm-unread-count="{{ $unreadMemoCounts[$memoCategory] }}"
                                        aria-label="{{ $unreadMemoCounts[$memoCategory] }} unread SDMs at your level"
                                        @class([
                                            'inline-flex min-w-5 shrink-0 items-center justify-center rounded-full px-1.5 py-0.5 text-xs font-bold leading-none',
                                            'bg-red-600 text-white' => $unreadMemoCounts[$memoCategory] > 0,
                                            'bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300' => $unreadMemoCounts[$memoCategory] === 0,
                                        ])
                                    >{{ $unreadMemoCounts[$memoCategory] }}</span>
                                @endif
                            </a>
                        </li>
                    @endforeach
                    @can('create', \App\Models\ServiceDeficiencyMemo::class)
                        <li>
                            <a
                                href="{{ route('sdm-memos.drafts') }}"
                                title="Drafts"
                                @if (request()->routeIs('sdm-memos.drafts')) aria-current="page" @endif
                                class="{{ $baseClasses }} {{ request()->routeIs('sdm-memos.drafts') ? $activeClasses : $idleClasses }}"
                            >
                                <span class="flex-1">Drafts</span>
                                <span
                                    data-sdm-draft-count="{{ $savedDraftCount }}"
                                    aria-label="{{ $savedDraftCount }} saved {{ Str::plural('draft', $savedDraftCount) }}"
                                    @class([
                                        'inline-flex min-w-5 shrink-0 items-center justify-center rounded-full px-1.5 py-0.5 text-xs font-bold leading-none',
                                        'bg-red-600 text-white' => $savedDraftCount > 0,
                                        'bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300' => $savedDraftCount === 0,
                                    ])
                                >{{ $savedDraftCount }}</span>
                            </a>
                        </li>
                    @endcan
                </ul>
            @endif
        @endcan
        @if (Auth::user()->hasRole(\App\Enums\UserRole::Aft))
            @can('create', \App\Models\AftCashCheckReport::class)
                <a href="{{ route('aft-cash-check-reports.create') }}" title="Create Cash Check Entry" class="{{ $baseClasses }} bg-emerald-700 text-white hover:bg-emerald-800">
                    <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-width="2" d="M12 5v14M5 12h14" /></svg>
                    <span x-show="! collapsed || mobileOpen" x-transition.opacity>Create Cash Check Entry</span>
                </a>
            @endcan
        @else
            @can('create', \App\Models\ServiceDeficiencyMemo::class)
                <a href="{{ route('sdm-memos.create') }}" title="Create SDM memo" class="{{ $baseClasses }} bg-emerald-700 text-white hover:bg-emerald-800">
                    <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-width="2" d="M12 5v14M5 12h14" /></svg>
                    <span x-show="! collapsed || mobileOpen" x-transition.opacity>Create New SDM</span>
                </a>
            @endcan
        @endif

        @can('viewPenaltyLetterRegister', \App\Models\ServiceDeficiencyMemo::class)
            <a href="{{ route('penalty-letters.index') }}" title="Generate Penalty Letter"
                @if(request()->routeIs('penalty-letters.*')) aria-current="page" @endif
                class="{{ $baseClasses }} {{ request()->routeIs('penalty-letters.*') ? $activeClasses : $idleClasses }}">
                <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M5 21V3h10l4 4v14H5ZM14 3v5h5M9 12h6M9 16h3"/></svg>
                <span x-show="! collapsed || mobileOpen">Generate Penalty Letter</span>
            </a>
        @endcan

        @can(\App\Enums\UserPermission::ViewRecallLetters->value)
            <a href="{{ route('recall-letters.index') }}" title="Recall letters" class="{{ $baseClasses }} {{ request()->routeIs('recall-letters.*') ? $activeClasses : $idleClasses }}">
                <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M3 6h18v13H3z M3 6l9 7 9-7"/></svg>
                <span x-show="! collapsed || mobileOpen">Recall letters</span>
            </a>
        @endcan

        @can('viewEmployeeHistory', \App\Models\ServiceDeficiencyMemo::class)
            <a href="{{ route('employee-history.index') }}" title="Employee history" class="{{ $baseClasses }} {{ request()->routeIs('employee-history.*') || request()->routeIs('sdm-memos.employee-history') ? $activeClasses : $idleClasses }}">
                <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M3 11a9 9 0 1 1 3 7M3 4v7h7m2-4v5l3 2" /></svg>
                <span x-show="! collapsed || mobileOpen" class="truncate">Employee history</span>
            </a>
        @endcan

        @can('viewAny', \App\Models\AftCashCheckReport::class)
            <a href="{{ route('aft-cash-check-reports.index') }}" title="AFT cash-check reports" class="{{ $baseClasses }} {{ request()->routeIs('aft-cash-check-reports.*') ? $activeClasses : $idleClasses }}">
                <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M7 3h10v18H7zM10 7h4M10 11h4M10 15h4" /></svg>
                <span x-show="! collapsed || mobileOpen" class="flex-1">AFT cash checks</span>
                @if($pendingCashCheckCount > 0)<span data-cash-check-pending-count="{{ $pendingCashCheckCount }}" class="rounded-full bg-red-600 px-2 py-0.5 text-xs font-bold text-white" aria-label="{{ $pendingCashCheckCount }} cash-check reports awaiting your action">{{ $pendingCashCheckCount }}</span>@endif
            </a>
        @endcan

        @can(\App\Enums\UserPermission::ViewUsers->value)
            <p x-show="! collapsed || mobileOpen" class="px-3 pb-1 pt-5 text-xs font-bold uppercase tracking-wider text-gray-400">User management</p>
            <a href="{{ route('users.all') }}" title="All users" class="{{ $baseClasses }} {{ request()->routeIs('users.all') ? $activeClasses : $idleClasses }}">
                <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M16 20v-1.5a4.5 4.5 0 0 0-4.5-4.5h-4A4.5 4.5 0 0 0 3 18.5V20M9.5 10a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7ZM17 11a3 3 0 1 0 0-6M17 15a4 4 0 0 1 4 4v1" /></svg>
                <span x-show="! collapsed || mobileOpen">All users</span>
            </a>
            @can(\App\Enums\UserPermission::CreateUsers->value)
                <a href="{{ route('users.create_any') }}" title="Add user" class="{{ $baseClasses }} {{ request()->routeIs('users.create_any') ? $activeClasses : $idleClasses }}">
                    <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M15 19a6 6 0 0 0-12 0M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM19 8v6M16 11h6" /></svg>
                    <span x-show="! collapsed || mobileOpen">Add user</span>
                </a>
            @endcan
            @foreach ($navigationRoles as $role)
                <a href="{{ route('users.index', $role->name) }}" title="{{ \App\Support\RoleLabel::plural($role->name) }}" class="{{ $baseClasses }} {{ request()->routeIs('users.*') && request()->route('role') === $role->name ? $activeClasses : $idleClasses }}">
                    <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M16 20v-1.5a4.5 4.5 0 0 0-4.5-4.5h-4A4.5 4.5 0 0 0 3 18.5V20M9.5 10a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7ZM17 11a3 3 0 0 0 0-6M21 20v-1.5a4 4 0 0 0-3-3.87" /></svg>
                    <span x-show="! collapsed || mobileOpen" class="truncate">{{ \App\Support\RoleLabel::plural($role->name) }}</span>
                </a>
            @endforeach
        @endcan

        @canany([\App\Enums\UserPermission::ManageRoles->value, \App\Enums\UserPermission::ManageSdmHierarchy->value, \App\Enums\UserPermission::ManageLines->value, \App\Enums\UserPermission::ManageStations->value, \App\Enums\UserPermission::ManageContractors->value, \App\Enums\UserPermission::ManageContracts->value])
            <p x-show="! collapsed || mobileOpen" class="px-3 pb-1 pt-5 text-xs font-bold uppercase tracking-wider text-gray-400">Administration</p>
        @endcanany
        @foreach ([
            [\App\Enums\UserPermission::ManageRoles->value, 'roles.index', 'roles.*', 'Roles & permissions'],
            // [\App\Enums\UserPermission::ManageSdmHierarchy->value, 'hierarchies.index', 'hierarchies.*', 'SDM hierarchy'],
            [\App\Enums\UserPermission::ManageLines->value, 'lines.index', 'lines.*', 'Lines'],
            [\App\Enums\UserPermission::ManageStations->value, 'stations.index', 'stations.*', 'Stations'],
            [\App\Enums\UserPermission::ManageContractors->value, 'contractors.index', 'contractors.*', 'Contractors'],
            [\App\Enums\UserPermission::ManageContractors->value, 'outsourced-staff.index', 'outsourced-staff.*', 'Outsourced staff'],
            [\App\Enums\UserPermission::ManageContracts->value, 'contracts.index', 'contracts.*', 'Service contracts'],
            [\App\Enums\UserPermission::ManageContracts->value, 'contract-station-mapping.index', 'contract-station-mapping.*', 'Contract station mapping'],
        ] as [$permission, $route, $pattern, $label])
            @can($permission)
                <a href="{{ route($route) }}" title="{{ $label }}" class="{{ $baseClasses }} {{ request()->routeIs($pattern) ? $activeClasses : $idleClasses }}">
                    <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M4 7h16M4 12h16M4 17h16" /></svg>
                    <span x-show="! collapsed || mobileOpen" class="truncate">{{ $label }}</span>
                </a>
            @endcan
        @endforeach
        @if ($canReviewFeedback)
            <a href="{{ route('feedback.index') }}" title="User feedback" class="{{ $baseClasses }} {{ request()->routeIs('feedback.index', 'feedback.show') ? $activeClasses : $idleClasses }}">
                <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M7 8h10M7 12h6M21 11a8 8 0 0 1-8 8H7l-4 3V7a4 4 0 0 1 4-4h6a8 8 0 0 1 8 8Z" /></svg>
                <span x-show="! collapsed || mobileOpen" class="truncate">User feedback</span>
            </a>
        @endif
        @can('viewAny', \App\Models\AuditLog::class)
            <a href="{{ route('user-activity.index') }}" title="User activity" class="{{ $baseClasses }} {{ request()->routeIs('user-activity.*') ? $activeClasses : $idleClasses }}">
                <svg class="h-5 w-5 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 4h6m-6 0H6v17h12V4h-3M9 4v3h6V4M9 12h6M9 16h6" /></svg>
                <span x-show="! collapsed || mobileOpen" class="truncate">User activity</span>
            </a>
        @endcan
    </nav>

    </aside>
@endif

<header data-account-header class="sticky top-0 z-30 flex min-h-16 flex-wrap items-center justify-between gap-x-4 gap-y-2 border-b border-gray-200 bg-white/95 px-4 py-2 shadow-sm backdrop-blur sm:px-6 dark:border-gray-700 dark:bg-gray-800/95">
    <div class="flex min-w-0 flex-1 items-center gap-3">
        @if ($showSidebar)
            <button type="button" @click="mobileOpen = true" class="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-lg text-gray-600 hover:bg-gray-100 md:hidden dark:text-gray-300 dark:hover:bg-gray-700">
                <span class="sr-only">Open sidebar</span>
                <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" /></svg>
            </button>
        @else
            <a href="{{ $isStationController ? route('sdm-memos.create') : route('dashboard') }}" class="group flex shrink-0 items-center gap-3 rounded-lg focus:outline-none focus:ring-2 focus:ring-emerald-500">
                <x-application-logo class="h-10 w-12 shrink-0 transition-transform group-hover:scale-105" />
                @if ($breadcrumbs === [])
                    <span class="hidden truncate text-sm font-black tracking-tight text-gray-950 sm:block dark:text-white">SDM Workspace</span>
                @endif
            </a>
        @endif

        @if ($breadcrumbs)
            <x-breadcrumbs :items="$breadcrumbs" />
        @else
            @isset($topbarHeading)
                <div class="min-w-0 flex-1">{{ $topbarHeading }}</div>
            @endisset
        @endif
    </div>

    @if ($isStationController)
        <nav data-station-controller-navigation aria-label="Station Controller navigation" class="order-last w-full min-w-0 overflow-x-auto lg:order-none lg:w-auto lg:flex-1">
            <div class="mx-auto flex w-max items-center gap-2">
                @foreach ([
                    ['route' => 'sdm-memos.create', 'label' => 'Create New SDM'],
                    ['route' => 'sdm-memos.index', 'label' => 'View All'],
                    ['route' => 'sdm-memos.drafts', 'label' => 'Drafts'],
                ] as $item)
                    <a
                        href="{{ route($item['route']) }}"
                        @if (request()->routeIs($item['route'])) aria-current="page" @endif
                        @class([
                            'inline-flex min-h-10 items-center justify-center whitespace-nowrap rounded-xl border px-4 py-2 text-xs font-semibold shadow-sm transition focus:outline-none focus:ring-2 focus:ring-emerald-500 focus:ring-offset-2 dark:focus:ring-offset-gray-800 sm:text-sm',
                            'border-emerald-700 bg-emerald-700 text-white hover:border-emerald-800 hover:bg-emerald-800' => request()->routeIs($item['route']),
                            'border-gray-300 bg-white text-gray-700 hover:border-emerald-300 hover:bg-emerald-50 hover:text-emerald-800 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:border-emerald-700 dark:hover:bg-emerald-950 dark:hover:text-emerald-300' => ! request()->routeIs($item['route']),
                        ])
                    >{{ $item['label'] }}</a>
                @endforeach
            </div>
        </nav>
    @endif

    <div class="ml-auto flex shrink-0 items-center gap-2">
        @if ($feedbackInboxUrl && $unreadFeedbackReplyCount > 0)
            <a href="{{ $feedbackInboxUrl }}" aria-label="{{ trans_choice('{1} :count unread feedback reply|[2,*] :count unread feedback replies', $unreadFeedbackReplyCount) }}" class="inline-flex min-h-10 items-center gap-1 rounded-xl bg-emerald-100 px-2 py-2 text-xs font-semibold text-emerald-900 hover:bg-emerald-200 focus:outline-none focus:ring-2 focus:ring-emerald-500 sm:gap-1.5 sm:px-3 dark:bg-emerald-950 dark:text-emerald-200 dark:hover:bg-emerald-900">
                <svg class="h-4 w-4 sm:hidden" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="m9 8-5 5 5 5m-5-5h11a4 4 0 0 0 4-4V6" /></svg>
                <span class="hidden sm:inline">Replies</span>
                <span class="rounded-full bg-emerald-700 px-1.5 text-white" aria-hidden="true">{{ $unreadFeedbackReplyCount }}</span>
            </a>
        @endif
        @php
            $feedbackControlClasses = 'inline-flex min-h-10 items-center gap-2 rounded-xl border border-gray-300 px-3 py-2 text-xs font-semibold text-gray-700 transition hover:bg-gray-100 focus:outline-none focus:ring-2 focus:ring-emerald-500 sm:text-sm dark:border-gray-600 dark:text-gray-200 dark:hover:bg-gray-700';
        @endphp
        @if ($canReviewFeedback)
            <a data-feedback-link href="{{ route('feedback.index') }}" class="{{ $feedbackControlClasses }}">
        @else
            <button data-feedback-trigger type="button" @click="$dispatch('open-feedback')" aria-haspopup="dialog" class="{{ $feedbackControlClasses }}">
        @endif
            <svg class="hidden h-4 w-4 sm:block" viewBox="0 0 24 24" fill="none" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M7 8h10M7 12h6M21 11a8 8 0 0 1-8 8H7l-4 3V7a4 4 0 0 1 4-4h6a8 8 0 0 1 8 8Z" /></svg>
            Feedback
        @if ($canReviewFeedback)
            </a>
        @else
            </button>
        @endif
        <x-dropdown align="right" width="48">
            <x-slot name="trigger">
                <button type="button" aria-haspopup="menu" :aria-expanded="open" class="flex items-center gap-3 rounded-xl px-2 py-1.5 text-left transition hover:bg-gray-100 focus:outline-none focus:ring-2 focus:ring-emerald-500 dark:hover:bg-gray-700">
                    <span class="flex h-9 w-9 items-center justify-center rounded-full bg-emerald-100 text-sm font-black uppercase text-emerald-800 dark:bg-emerald-950 dark:text-emerald-300">{{ str(Auth::user()->name)->substr(0, 1) }}</span>
                    <span class="hidden min-w-0 sm:block"><span class="block max-w-40 truncate text-sm font-bold text-gray-900 dark:text-white">{{ Auth::user()->name }}</span><span class="block max-w-40 truncate text-xs text-gray-500 dark:text-gray-400">Account</span></span>
                    <svg class="hidden h-4 w-4 text-gray-400 sm:block" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.17l3.71-3.94a.75.75 0 1 1 1.08 1.04l-4.25 4.5a.75.75 0 0 1-1.08 0l-4.25-4.5a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd" /></svg>
                </button>
            </x-slot>
            <x-slot name="content">
                <div class="border-b border-gray-100 px-4 py-3 dark:border-gray-600"><p class="truncate text-sm font-semibold text-gray-900 dark:text-white">{{ Auth::user()->name }}</p><p class="truncate text-xs text-gray-500 dark:text-gray-400">{{ Auth::user()->email }}</p></div>
                <x-dropdown-link :href="route('profile.edit')">Change password</x-dropdown-link>
                @if ($feedbackInboxUrl)
                    <x-dropdown-link :href="$feedbackInboxUrl">My feedback</x-dropdown-link>
                @endif
                @if ($canReviewFeedback)
                    <x-dropdown-link :href="route('feedback.index')">User feedback</x-dropdown-link>
                @endif
                <form method="POST" action="{{ route('logout') }}">@csrf<button type="submit" class="block w-full px-4 py-2 text-left text-sm text-rose-700 transition hover:bg-rose-50 focus:outline-none dark:text-rose-300 dark:hover:bg-rose-950">Log out</button></form>
            </x-slot>
        </x-dropdown>
    </div>
</header>
