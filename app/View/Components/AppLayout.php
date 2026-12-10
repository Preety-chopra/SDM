<?php

namespace App\View\Components;

use App\Support\RoleLabel;
use Illuminate\View\Component;
use Illuminate\View\View;

class AppLayout extends Component
{
    /** @param array<int, array{label: string, url: string}> $breadcrumbParents */
    public function __construct(public ?string $title = null, public array $breadcrumbParents = []) {}

    /**
     * Get the view / contents that represents the component.
     */
    public function render(): View
    {
        return view('layouts.app', [
            'breadcrumbs' => $this->breadcrumbs(),
            'showSidebar' => $this->showSidebar(),
        ]);
    }

    private function showSidebar(): bool
    {
        return ! $this->isStationController();
    }

    private function isStationController(): bool
    {
        return request()->user()?->isStationController() ?? false;
    }

    /** @return array<int, array{label: string, url: ?string}> */
    private function breadcrumbs(): array
    {
        if (request()->routeIs('dashboard')) {
            return [];
        }

        $parents = $this->breadcrumbParents;

        if ($parents === []) {
            $section = match (true) {
                request()->routeIs('sdm-memos.*') => ['Service Deficiency Memos', 'sdm-memos.index'],
                request()->routeIs('aft-cash-check-reports.*') => ['AFT Cash Check Reports', 'aft-cash-check-reports.index'],
                request()->routeIs('contracts.*') => ['Service contracts', 'contracts.index'],
                request()->routeIs('contract-station-mapping.*') => ['Contract station mapping', 'contract-station-mapping.index'],
                request()->routeIs('roles.*') => ['Roles & permissions', 'roles.index'],
                request()->routeIs('outsourced-staff.*') => ['Outsourced staff', 'outsourced-staff.index'],
                request()->routeIs('lines.*') => ['Lines', 'lines.index'],
                request()->routeIs('recall-letters.*') => ['Recall letters', 'recall-letters.index'],
                request()->routeIs('feedback.inbox', 'feedback.thread') => ['My feedback', 'feedback.inbox'],
                request()->routeIs('feedback.*') => ['User feedback', 'feedback.index'],
                default => null,
            };

            if ($section !== null && ! request()->routeIs($section[1])) {
                $parents[] = ['label' => $section[0], 'url' => route($section[1])];
            }

            if (request()->routeIs('users.create')) {
                $role = request()->route('role');
                $parents[] = ['label' => RoleLabel::plural($role), 'url' => route('users.index', $role)];
            }

            if (request()->routeIs('sdm-memos.employee-history')) {
                $parents[] = ['label' => 'SDM details', 'url' => route('sdm-memos.show', request()->route('sdm_memo'))];
            }
        }

        return [
            ['label' => 'Dashboard', 'url' => route('dashboard')],
            ...$parents,
            ['label' => $this->title ?? config('app.name', 'SDM Workspace'), 'url' => null],
        ];
    }
}
