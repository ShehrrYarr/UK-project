@props(['state'])
@php([$color, $label] = [
    'working' => ['success', 'At work'], 'on_break' => ['info', 'On a break'], 'late' => ['warning', 'Late'], 'absent' => ['danger', 'Absent'], 'coming' => ['secondary', 'Coming'],
    'finished' => ['primary', 'Finished'], 'done' => ['primary', 'Finished'], 'leave' => ['info', 'On leave'], 'to_check' => ['warning', 'To check'], 'recorded' => ['secondary', 'Not approved'],
    'open' => ['secondary', 'Not approved'], 'approved' => ['success', 'Approved'], 'rejected' => ['danger', 'Rejected'],
][$state])
<x-ui.badge :color="$color">{{ $label }}</x-ui.badge>
