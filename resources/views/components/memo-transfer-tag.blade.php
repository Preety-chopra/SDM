@props(['handover'])

@php($prefix = $handover->event === 'memo.station_manager.handed_over' ? 'station_manager' : 'line_manager')
<span {{ $attributes->class('inline-flex flex-wrap gap-1 rounded-md bg-amber-100 px-2.5 py-1 text-xs font-semibold text-amber-900 dark:bg-amber-950 dark:text-amber-200') }}>
    <span>Transferred by:</span>
    <span>{{ $handover->before_values[$prefix.'_name'] ?? '—' }} / {{ $handover->before_values[$prefix.'_employee_number'] ?? '—' }}</span>
</span>
